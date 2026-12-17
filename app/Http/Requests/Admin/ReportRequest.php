<?php

namespace App\Http\Requests\Admin;

use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

// GET /admin/reports/{type} and /admin/reports/{type}/export: the date range
class ReportRequest extends FormRequest
{
    // The permission check already happens in the route middleware (reports.view / reports.export)
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Phnom Penh days (YYYY-MM-DD), both included. Empty = the last 30 days.
            'date_from' => ['nullable', 'date_format:Y-m-d', 'required_with:date_to'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'required_with:date_from', 'after_or_equal:date_from'],
        ];
    }

    // A range of at most 366 days, so one report never reads years of orders at once
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty() || ! $this->filled('date_from')) {
                    return;
                }

                $days = CarbonImmutable::parse($this->input('date_from'))->diffInDays(CarbonImmutable::parse($this->input('date_to'))) + 1;

                if ($days > ReportService::MAX_DAYS) {
                    $validator->errors()->add('date_to', __('shop.report.range_too_long', ['days' => ReportService::MAX_DAYS]));
                }
            },
        ];
    }

    /**
     * The chosen range, or the default one.
     *
     * @return array{0: string, 1: string}
     */
    public function range(): array
    {
        return $this->filled('date_from')
            ? [$this->input('date_from'), $this->input('date_to')]
            : ReportService::defaultRange();
    }
}
