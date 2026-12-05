<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\HttpMethod;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServiceRequest extends FormRequest
{
    /** An RFC 9110 token, the only thing a header name may be. */
    private const HEADER_NAME = "/^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/";

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // Shown to readers on the public page, so it is subject to the same rule as a
            // service name: no internal detail (STAT-43).
            'group' => ['nullable', 'string', 'max:255'],
            'uptime_target' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'url' => ['required', 'url:http,https', 'max:255'],
            'http_method' => ['required', Rule::enum(HttpMethod::class)],
            'expected_status_code' => ['required', 'integer', 'min:100', 'max:599'],
            // Optional. Empty means status code and response time only, as before.
            // Refused rather than silently ignored when paired with HEAD: a HEAD response
            // has no body, so the assertion could never pass and the service would sit
            // permanently down for a reason nobody could see (STAT-40 vs STAT-22).
            'expected_body' => [
                'nullable',
                'string',
                'max:255',
                Rule::prohibitedIf(fn (): bool => $this->input('http_method') === HttpMethod::Head->value),
            ],
            // Names and values Guzzle would refuse to send are refused here instead: a
            // request that cannot be built fails its check every minute (STAT-67).
            'headers' => [
                'nullable',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    foreach (array_keys(is_array($value) ? $value : []) as $name) {
                        if (preg_match(self::HEADER_NAME, (string) $name) !== 1) {
                            $fail('Header names may only contain letters, digits and !#$%&\'*+-.^_`|~.');

                            return;
                        }
                    }
                },
            ],
            'headers.*' => ['nullable', 'string', 'max:1000', 'not_regex:/[\x00-\x08\x0A-\x1F\x7F]/'],
            'interval_seconds' => ['required', 'integer', 'min:30', 'max:86400'],
            'timeout_seconds' => ['required', 'integer', 'min:1', 'max:60'],
            'degraded_threshold_ms' => ['required', 'integer', 'min:1', 'max:60000'],
            'is_active' => ['required', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'url.url' => 'Enter a full address including http:// or https://.',
            'interval_seconds.min' => 'Check no more often than once every 30 seconds.',
            'timeout_seconds.max' => 'A timeout over 60 seconds would outlast the check itself.',
            'headers.*.not_regex' => 'Header values cannot contain line breaks or other control characters.',
            'expected_body.prohibited' => 'A HEAD request has no body to match. Use GET, or clear the expected content.',
        ];
    }
}
