<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PlanTier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-10-26 10:00:00');
    config(['services.paystack.secret_key' => 'sk_test_secret', 'services.paystack.callback_url' => 'https://app.test/billing']);
    $this->h = hierarchyFixture(); // 4 open facilities, 5 active accounts
    $this->org = Organization::query()->orderBy('id')->firstOrFail();
    $this->org->update(['plan' => Plan::Trial, 'trial_ends_at' => '2026-10-01', 'paid_until' => null]); // the trial has ended
    $this->admin = $this->h['users']['admin'];
    $this->starter = PlanTier::where('name', 'Starter')->firstOrFail(); // ₦25,000 / ₦250,000 a year: 5 facilities, 15 accounts
    $this->standard = PlanTier::where('name', 'Standard')->firstOrFail(); // ₦75,000 / ₦750,000 a year: 25 facilities, 75 accounts

    // One fake for the whole test; ($this->paystack)([...]) changes what verify answers next.
    $this->verify = [];
    Http::fake([
            'api.paystack.co/transaction/initialize' => fn (HttpRequest $r) => Http::response(['status' => true, 'message' => 'ok', 'data' => [
                'authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc', 'reference' => $r['reference'],
            ]]),
            'api.paystack.co/transaction/verify/*' => fn (HttpRequest $r) => Http::response(['status' => true, 'message' => 'ok', 'data' => [
                'id' => 99, 'status' => 'success', 'reference' => basename($r->url()), 'amount' => Payment::latest('id')->value('amount_kobo'),
                'currency' => 'NGN', 'channel' => 'card', 'paid_at' => '2026-10-26T09:05:00Z', 'gateway_response' => 'Successful', ...$this->verify,
            ]]),
    ]);
    $this->paystack = function (array $verify = []) {
        $this->verify = $verify;
    };
    // Each request as a request would see it: the admin and their organization freshly loaded.
    $this->asAdmin = fn () => $this->actingAs($this->admin->fresh());
    $this->checkout = function (PlanTier $tier, string $cycle = 'monthly') {
        ($this->paystack)();

        return ($this->asAdmin)()->postJson('/api/v1/billing/checkout', ['plan_tier_id' => $tier->id, 'billing_cycle' => $cycle]);
    };
    $this->webhook = function (array $body, ?string $secret = 'sk_test_secret') {
        $json = json_encode($body);

        return $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $json, $secret),
        ], $json);
    };
});

it('shows admins the tiers on offer, and no one else', function () {
    $this->standard->update(['is_active' => false]);

    $this->actingAs($this->admin)->getJson('/api/v1/billing/plans')->assertOk()
        ->assertJsonPath('data.0.name', 'Starter')->assertJsonPath('data.0.monthly_price', 25000)->assertJsonPath('data.0.annual_price', 250000)
        ->assertJsonPath('data.0.max_facilities', 5)->assertJsonPath('data.1.name', 'Enterprise')
        ->assertJsonPath('data.1.max_accounts', null)->assertJsonCount(2, 'data');

    $this->actingAs($this->h['users']['federal'])->getJson('/api/v1/billing/plans')->assertForbidden();
    $this->actingAs($this->h['users']['federal'])->getJson('/api/v1/billing/payments')->assertForbidden();
});

it('starts a Paystack checkout for a tier, monthly or annually', function () {
    ($this->checkout)($this->standard)->assertCreated()->assertJsonPath('data.amount', 75000)
        ->assertJsonPath('data.billing_cycle', 'monthly')->assertJsonPath('data.months', 1);

    $res = ($this->checkout)($this->standard, 'annual')->assertCreated()
        ->assertJsonPath('authorization_url', 'https://checkout.paystack.com/abc')
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.amount', 750000)
        ->assertJsonPath('data.plan_tier.name', 'Standard')->assertJsonPath('data.billing_cycle', 'annual')->assertJsonPath('data.months', 12);

    $reference = $res->json('data.reference');
    expect($reference)->toStartWith("SUB-{$this->org->id}-");
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/transaction/initialize')
        && $r['amount'] === 75_000_000 && $r['email'] === $this->admin->email && $r['reference'] === $reference
        && $r['callback_url'] === 'https://app.test/billing' && $r->hasHeader('Authorization', 'Bearer sk_test_secret'));

    // Nothing changes until it's paid.
    expect($this->org->fresh()->effectivePlan())->toBe(Plan::Expired);
});

it('refuses checkouts it can’t take', function () {
    ($this->paystack)();
    $post = fn (User $u, array $body) => $this->actingAs($u->fresh())->postJson('/api/v1/billing/checkout', $body);

    $post($this->h['users']['state'], ['plan_tier_id' => $this->starter->id, 'billing_cycle' => 'monthly'])->assertForbidden();
    $post($this->admin, ['plan_tier_id' => $this->starter->id, 'billing_cycle' => 'quarterly'])->assertUnprocessable()->assertJsonValidationErrors('billing_cycle');
    $this->starter->update(['is_active' => false]);
    $post($this->admin, ['plan_tier_id' => $this->starter->id, 'billing_cycle' => 'monthly'])->assertUnprocessable()->assertJsonValidationErrors('plan_tier_id');

    // A paid plan with no end date has nothing to pay for.
    $this->org->update(['plan' => Plan::Paid, 'paid_until' => null]);
    $post($this->admin, ['plan_tier_id' => $this->standard->id, 'billing_cycle' => 'monthly'])->assertUnprocessable()->assertJsonValidationErrors('plan_tier_id');

    // Without a secret key there's no online payment.
    $this->org->update(['plan' => Plan::Trial]);
    config(['services.paystack.secret_key' => null]);
    $post($this->admin, ['plan_tier_id' => $this->standard->id, 'billing_cycle' => 'monthly'])->assertStatus(503)->assertJsonPath('code', 'payment_gateway_error');
    expect(Payment::latest('id')->first()->status)->toBe('failed');
});

it('applies a payment once Paystack confirms it, and only once', function () {
    $reference = ($this->checkout)($this->starter)->json('data.reference');

    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk()
        ->assertJsonPath('data.status', 'success')->assertJsonPath('data.channel', 'card')
        ->assertJsonPath('data.period_start', '2026-10-26')->assertJsonPath('data.period_end', '2026-11-25');

    $org = $this->org->fresh();
    expect($org->effectivePlan())->toBe(Plan::Paid)
        ->and($org->plan_tier_id)->toBe($this->starter->id)
        ->and($org->paid_until->toDateString())->toBe('2026-11-25');
    ($this->asAdmin)()->getJson('/api/v1/auth/me')->assertJsonPath('data.organization.plan', 'paid')
        ->assertJsonPath('data.organization.tier.name', 'Starter')
        ->assertJsonPath('data.organization.limits', [
            'max_accounts' => 15, 'accounts_in_use' => 5, 'max_facilities' => 5, 'facilities_in_use' => 4,
        ]);

    // Verifying again (or the webhook arriving after) doesn't ask Paystack or extend anything.
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk();
    Http::assertSentCount(2); // initialize + one verify
    ($this->webhook)(['event' => 'charge.success', 'data' => ['reference' => $reference, 'status' => 'success', 'amount' => 2_500_000, 'currency' => 'NGN']])->assertOk();
    expect($this->org->fresh()->paid_until->toDateString())->toBe('2026-11-25');

    ($this->asAdmin)()->getJson('/api/v1/billing/payments')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', $reference);
});

it('doesn’t apply a payment for the wrong amount, or one that failed', function () {
    $reference = ($this->checkout)($this->starter)->json('data.reference');
    ($this->paystack)(['amount' => 100]);
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk()->assertJsonPath('data.status', 'failed');
    expect($this->org->fresh()->plan)->toBe(Plan::Trial);

    $reference = ($this->checkout)($this->starter)->json('data.reference');
    ($this->paystack)(['status' => 'abandoned', 'gateway_response' => 'The transaction was not completed']);
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk()
        ->assertJsonPath('data.status', 'abandoned')->assertJsonPath('data.failure_reason', 'The transaction was not completed');

    // Still with the payer: stays pending.
    $reference = ($this->checkout)($this->starter)->json('data.reference');
    ($this->paystack)(['status' => 'ongoing']);
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk()->assertJsonPath('data.status', 'pending');
    expect($this->org->fresh()->plan)->toBe(Plan::Trial);

    // Another organization's reference is a 404.
    $this->actingAs(User::factory()->create(['role' => UserRole::Owner, 'organization_id' => null]));
    $other = Organization::create(['name' => 'Other', 'plan' => Plan::Trial]);
    Payment::query()->whereKey(Payment::latest('id')->value('id'))->update(['organization_id' => $other->id]);
    $this->actingAs($this->admin)->postJson("/api/v1/billing/payments/{$reference}/verify")->assertNotFound();
});

it('settles payments from Paystack’s signed webhook', function () {
    $reference = ($this->checkout)($this->standard, 'annual')->json('data.reference');
    $event = ['event' => 'charge.success', 'data' => ['id' => 7, 'reference' => $reference, 'status' => 'success', 'amount' => 75_000_000, 'currency' => 'NGN', 'channel' => 'bank_transfer']];

    ($this->webhook)($event, 'not-the-secret')->assertUnauthorized();
    expect(Payment::where('reference', $reference)->value('status'))->toBe('pending');

    ($this->webhook)($event)->assertOk();
    $payment = Payment::where('reference', $reference)->first();
    expect($payment->status)->toBe('success')->and($payment->channel)->toBe('bank_transfer')
        ->and($this->org->fresh()->paid_until->toDateString())->toBe('2027-10-25');

    // Unknown references and other events are acknowledged and ignored.
    ($this->webhook)(['event' => 'charge.success', 'data' => ['reference' => 'NOT-OURS', 'status' => 'success']])->assertOk();
    ($this->webhook)(['event' => 'transfer.success', 'data' => []])->assertOk();
});

it('extends the same tier from its last day, and converts days left when changing tier', function () {
    $this->org->update(['plan' => Plan::Paid, 'plan_tier_id' => $this->starter->id, 'paid_until' => '2026-11-04']); // 10 days left

    // Same tier: on from its last day.
    $reference = ($this->checkout)($this->starter)->json('data.reference');
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")
        ->assertJsonPath('data.period_start', '2026-11-05')->assertJsonPath('data.period_end', '2026-12-04')->assertJsonPath('data.credit_days', 0);

    // Bigger tier: starts today; 40 days of Starter (₦25k) are worth 13 days of Standard (₦75k).
    $reference = ($this->checkout)($this->standard)->json('data.reference');
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")
        ->assertJsonPath('data.period_start', '2026-10-26')->assertJsonPath('data.credit_days', 13)
        ->assertJsonPath('data.period_end', '2026-12-08');
    expect($this->org->fresh()->plan_tier_id)->toBe($this->standard->id);

    // A paid plan the owner set without a tier keeps its days; the tier follows them.
    $this->org->update(['plan_tier_id' => null, 'paid_until' => '2026-10-31']);
    $reference = ($this->checkout)($this->starter)->json('data.reference');
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")
        ->assertJsonPath('data.period_start', '2026-11-01')->assertJsonPath('data.period_end', '2026-11-30');

    // A lapsed plan starts again today.
    $this->org->update(['paid_until' => '2026-10-01']);
    $reference = ($this->checkout)($this->starter, 'annual')->json('data.reference');
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")
        ->assertJsonPath('data.period_start', '2026-10-26')->assertJsonPath('data.period_end', '2027-10-25');
});

it('starts paid days the day after a running trial ends, so no trial days are lost', function () {
    $this->org->update(['plan' => Plan::Trial, 'trial_ends_at' => '2026-11-04']);

    $reference = ($this->checkout)($this->starter)->json('data.reference');
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")
        ->assertJsonPath('data.period_start', '2026-11-05')->assertJsonPath('data.period_end', '2026-12-04')->assertJsonPath('data.credit_days', 0);
    expect($this->org->fresh()->effectivePlan())->toBe(Plan::Paid);
});

it('gives a trial every feature with no limits, and turns an ended one read-only until it pays', function () {
    $this->org->update(['plan' => Plan::Trial, 'trial_ends_at' => '2026-11-24']); // 30 days, today included
    ($this->asAdmin)()->getJson('/api/v1/auth/me')->assertJsonPath('data.organization.plan', 'trial')
        ->assertJsonPath('data.organization.trial_ends_at', '2026-11-24')->assertJsonPath('data.organization.days_left', 30)
        ->assertJsonPath('data.organization.renewal_due', true)->assertJsonPath('data.organization.limits', null)
        ->assertJsonPath('data.organization.features', ['bulk_imports', 'delivery_scanning', 'push_notifications', 'supply_chain']);
    ($this->asAdmin)()->postJson('/api/v1/users', ['name' => 'Two', 'email' => 'fed2@example.test', 'role' => 'federal_officer'])->assertCreated();

    // Past its last day: reading works, changing doesn't — except paying, support and notifications.
    CarbonImmutable::setTestNow('2026-11-25 10:00:00');
    ($this->asAdmin)()->getJson('/api/v1/auth/me')->assertJsonPath('data.organization.plan', 'expired')
        ->assertJsonPath('data.organization.days_left', null)->assertJsonPath('data.organization.features', []);
    ($this->asAdmin)()->getJson('/api/v1/users')->assertOk();
    ($this->asAdmin)()->postJson('/api/v1/users', ['name' => 'Three', 'email' => 'fed3@example.test', 'role' => 'federal_officer'])
        ->assertStatus(402)->assertJsonPath('code', 'subscription_expired');
    $kawo = $this->h['facilities']['kawo'];
    $this->actingAs($this->h['users']['sdp']->fresh())->postJson("/api/v1/facilities/{$kawo->id}/stock-transactions", [])
        ->assertStatus(402)->assertJsonPath('code', 'subscription_expired');
    $this->actingAs($this->h['users']['sdp']->fresh())->postJson('/api/v1/support/messages', ['body' => 'How do we renew?'])->assertCreated();
    ($this->checkout)($this->starter)->assertCreated();
});

it('starts a self-signed-up or owner-made organization on a 30-day trial', function () {
    $org = Organization::create(['name' => 'Fresh']);
    expect($org->plan)->toBe(Plan::Trial)->and($org->trial_ends_at->toDateString())->toBe('2026-11-24')
        ->and($org->daysLeft())->toBe(30);
});

it('lets the owner set tiers and see each organization’s payments', function () {
    $owner = User::factory()->create(['role' => UserRole::Owner, 'organization_id' => null]);

    $this->actingAs($this->admin)->getJson('/api/v1/owner/plan-tiers')->assertForbidden();

    $this->actingAs($owner)->getJson('/api/v1/owner/plan-tiers')->assertOk()->assertJsonCount(3, 'data');
    $id = $this->postJson('/api/v1/owner/plan-tiers', ['name' => 'NGO', 'monthly_price' => 10000, 'annual_price' => 100000, 'max_facilities' => 2, 'max_accounts' => 6])
        ->assertCreated()->json('data.id');
    $this->putJson("/api/v1/owner/plan-tiers/{$id}", ['monthly_price' => 12000, 'annual_price' => 120000, 'is_active' => false])->assertOk()
        ->assertJsonPath('data.monthly_price', 12000)->assertJsonPath('data.annual_price', 120000)->assertJsonPath('data.is_active', false);
    $this->postJson('/api/v1/owner/plan-tiers', ['name' => 'Free money', 'monthly_price' => 0, 'annual_price' => 0])->assertUnprocessable();
    $this->postJson('/api/v1/owner/plan-tiers', ['name' => 'No year', 'monthly_price' => 1000])->assertUnprocessable()->assertJsonValidationErrors('annual_price');

    // The owner can put an organization on a tier by hand, or extend its trial.
    $this->putJson("/api/v1/owner/organizations/{$this->org->id}", ['plan' => 'trial', 'trial_ends_at' => '2026-11-10'])
        ->assertOk()->assertJsonPath('data.effective_plan', 'trial')->assertJsonPath('data.days_left', 16);
    $this->putJson("/api/v1/owner/organizations/{$this->org->id}", ['plan' => 'expired'])->assertUnprocessable();
    $this->putJson("/api/v1/owner/organizations/{$this->org->id}", ['plan' => 'paid', 'plan_tier_id' => $id, 'paid_until' => '2026-12-31'])
        ->assertOk()->assertJsonPath('data.plan_tier.name', 'NGO')->assertJsonPath('data.plan_tier.max_facilities', 2);

    $reference = ($this->checkout)($this->starter)->json('data.reference');
    $this->actingAs($owner)->getJson("/api/v1/owner/organizations/{$this->org->id}/payments")->assertOk()
        ->assertJsonPath('data.0.reference', $reference)->assertJsonPath('data.0.paid_by', $this->admin->name);
});

it('emails the admin who paid a receipt, once', function () {
    Illuminate\Support\Facades\Mail::fake();
    $reference = ($this->checkout)($this->standard, 'annual')->json('data.reference');

    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk()->assertJsonPath('data.status', 'success');
    ($this->asAdmin)()->postJson("/api/v1/billing/payments/{$reference}/verify")->assertOk(); // already settled

    Illuminate\Support\Facades\Mail::assertSent(App\Mail\PaymentReceipt::class, 1);
    Illuminate\Support\Facades\Mail::assertSent(App\Mail\PaymentReceipt::class, function (App\Mail\PaymentReceipt $mail) use ($reference) {
        $html = $mail->render();

        return $mail->hasTo($this->admin->email) && $mail->payment->reference === $reference
            && str_contains($html, '₦750,000.00') && str_contains($html, 'Standard, annual (12 months)');
    });
});
