<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The period a sales dashboard covers: Lagos days, inclusive; default the last 30 days. */
class SalesPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // each action authorizes the facility or area
    }

    public function rules(): array
    {
        return [
            /** First day (Y-m-d, Lagos). Default 29 days before date_to. */
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            /** Last day (Y-m-d, Lagos). Default today. At most a year after date_from. */
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (! $validator->errors()->isEmpty()) {
                    return;
                }
                [$from, $to] = $this->period();
                if ($from->diffInDays($to) > 365) {
                    $validator->errors()->add('date_from', 'Choose a period of at most a year.');
                }
            },
        ];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public function period(): array
    {
        $tz = config('app.business_timezone');
        $to = $this->filled('date_to') ? CarbonImmutable::parse($this->input('date_to'), $tz) : CarbonImmutable::today($tz);
        $from = $this->filled('date_from') ? CarbonImmutable::parse($this->input('date_from'), $tz) : $to->subDays(29);

        return [$from->startOfDay(), $to->startOfDay()];
    }
}
