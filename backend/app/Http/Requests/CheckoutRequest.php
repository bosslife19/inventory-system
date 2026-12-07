<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Support\HierarchyScope;
use App\Models\Payment;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /billing/checkout (the organization's admins). */
class CheckoutRequest extends FormRequest
{
    public function authorize(): Response
    {
        return HierarchyScope::for($this->user())->can(Permission::ManageBilling)
            ? Response::allow()
            : Response::deny('Only your organization’s admins pay for its plan.');
    }

    public function rules(): array
    {
        return [
            /** A tier on offer (GET /billing/plans). */
            'plan_tier_id' => ['required', 'integer', Rule::exists('plan_tiers', 'id')->where('is_active', true)],
            /**
             * Pay for a month, or a year at the tier's annual price.
             *
             * @var 'monthly'|'annual'
             */
            'billing_cycle' => ['required', 'string', Rule::in(array_keys(Payment::CYCLES))],
        ];
    }

    public function messages(): array
    {
        return ['plan_tier_id.exists' => 'That plan isn’t on offer any more.'];
    }
}
