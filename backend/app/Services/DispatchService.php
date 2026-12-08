<?php

namespace App\Services;

use App\Enums\DeliveryNoteStatus;
use App\Enums\TransactionType;
use App\Models\DeliveryNote;
use App\Models\Facility;
use App\Models\OrgUnit;
use App\Models\Product;
use App\Models\User;
use App\Support\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A store issuing stock down the chain to another facility in the system.
 *
 * The sender's side is immediate: one `issue` per line on its own Stock
 * Card. The receiver gets a draft delivery note (source_facility_id set) and
 * confirms it into receipts through DeliveryNoteService::confirm(), the same
 * as signing for a supplier's delivery — stock only lands in their balance
 * once someone there has checked it. Rejecting it puts the stock back on
 * the sender's card (DeliveryNoteService::reject()).
 */
class DispatchService
{
    public function __construct(private readonly StockLedgerService $ledger, private readonly CostBasis $costs) {}

    /**
     * Where a store may dispatch to, down the hierarchy: the stores of the
     * units directly below its own, the outlets on its own unit, and — when
     * its level's stores supply their whole subtree — every outlet below it.
     * On the default hierarchy: national → state stores; state → LGA stores
     * and SDPs in the state; LGA → SDPs in the LGA. Anyone else is an
     * external party — record a plain `issue`.
     *
     * @return Builder<Facility>
     */
    public function destinations(Facility $from): Builder
    {
        $query = Facility::query()->where('organization_id', $from->organization_id)->where('is_active', true)->whereKeyNot($from->id);
        $unit = $from->isStore() ? OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->with('level')->find($from->org_unit_id) : null;
        if ($unit === null) {
            return $query->whereRaw('1 = 0');
        }

        $children = OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->where('parent_id', $unit->id)->where('is_active', true)->select('id');
        $subtree = OrgUnit::withoutGlobalScope(OrgUnit::ORGANIZATION_SCOPE)->subtreeOf($unit)->select('id');

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $stores) => $stores->where('is_store', true)->whereIn('org_unit_id', $children))
            ->orWhere(fn (Builder $outlets) => $outlets->where('is_store', false)->when(
                $unit->level?->store_supplies_subtree,
                fn (Builder $o) => $o->whereIn('org_unit_id', $subtree),
                fn (Builder $o) => $o->where('org_unit_id', $unit->id),
            )));
    }

    public function canDispatchTo(Facility $from, Facility $to): bool
    {
        return $this->destinations($from)->whereKey($to->id)->exists();
    }

    /**
     * Issue every line off the sender's card and create the receiver's draft
     * delivery note, all or nothing. 422 keyed items.N.field (or
     * dispatched_date) when a line breaks a ledger rule.
     *
     * @param  array{voucher_no?: string|null, dispatched_date: string, comments?: string|null, items: list<array{product_id: int, batch_no?: string|null, quantity: int}>}  $data
     */
    public function dispatch(Facility $from, Facility $to, array $data, User $user, ?string $clientReference = null): DeliveryNote
    {
        return DB::transaction(function () use ($from, $to, $data, $user, $clientReference) {
            // Same lock the ledger takes, so a replayed client_reference can't race the first request.
            Facility::whereKey($from->id)->lockForUpdate()->firstOrFail();

            if ($clientReference !== null) {
                $existing = DeliveryNote::query()
                    ->where('source_facility_id', $from->id)
                    ->where('client_reference', $clientReference)
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            $date = CarbonImmutable::createFromFormat('!Y-m-d', $data['dispatched_date']);

            $note = DeliveryNote::create([
                'facility_id' => $to->id,
                'delivery_note_no' => $data['voucher_no'] ?? null,
                'source' => $from->name,
                'source_facility_id' => $from->id,
                'dispatched_date' => $date,
                // The receiver sets the real date when they confirm.
                'received_date' => $date,
                'capture_method' => 'manual',
                'comments' => $data['comments'] ?? null,
                'created_by' => $user->id,
                'client_reference' => $clientReference,
                'status' => DeliveryNoteStatus::Draft,
            ]);
            if ($note->delivery_note_no === null) {
                $note->update(['delivery_note_no' => sprintf('DSP-%06d', $note->id)]);
            }

            $products = Product::whereKey(array_column($data['items'], 'product_id'))->get()->keyBy('id');

            foreach (array_values($data['items']) as $i => $item) {
                $product = $products[$item['product_id']];
                try {
                    $issue = $this->ledger->record(
                        facility: $from,
                        product: $product,
                        type: TransactionType::Issue,
                        quantity: $item['quantity'],
                        transactionDate: $date,
                        performedBy: $user,
                        batchNo: $item['batch_no'] ?? null,
                        voucherNo: $note->delivery_note_no,
                        counterparty: $to->name,
                        comments: $data['comments'] ?? null,
                    );
                } catch (ValidationException $e) {
                    throw self::lineError($e, $i, $product, 'dispatched_date');
                }

                $note->items()->create([
                    'product_id' => $product->id,
                    'batch_no' => $issue->batch?->batch_no,
                    'expiry_date' => $issue->batch?->expiry_date,
                    'quantity' => $item['quantity'],
                    // The cost travels with the stock, so the receiver's profit is right too.
                    'unit_cost' => $this->costs->unitCost($from->id, $product, $issue->batch_id),
                    'source_transaction_id' => $issue->id,
                ]);
            }

            $lines = count($data['items']);
            AuditLog::record(
                'dispatch.created',
                "Issued {$note->delivery_note_no} to {$to->name} ({$lines} line".($lines === 1 ? '' : 's').'), awaiting their receipt',
                $note, $from, actor: $user,
            );

            return $note;
        });
    }

    /** Re-key a ledger failure onto the delivery line that caused it. */
    public static function lineError(ValidationException $e, int $i, Product $product, string $dateField): ValidationException
    {
        $messages = [];
        foreach ($e->errors() as $field => $errors) {
            $key = $field === 'transaction_date' ? $dateField : "items.{$i}.{$field}";
            $messages[$key] = 'Line '.($i + 1)." ({$product->name}): ".$errors[0];
        }

        return ValidationException::withMessages($messages);
    }
}
