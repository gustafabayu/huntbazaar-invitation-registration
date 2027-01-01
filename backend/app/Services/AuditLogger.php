<?php

namespace App\Services;

use App\Http\Middleware\RequestCorrelationId;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Appends redacted audit records for admin actions and security-relevant
 * transitions (REQ-ADMIN-006, SEC-CHECK-20). Never accepts passwords, raw
 * tokens, secrets, full birth dates, or full request payloads.
 */
class AuditLogger
{
    public const REDACTED = '[REDACTED]';

    private const SENSITIVE_KEY_PATTERN = '/password|token|secret|credential|authorization|cookie|birth_?date|full_?name|gender|email|payload/i';

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        ?User $actor,
        string $action,
        string $resourceType,
        string|int $resourceId,
        string $outcome,
        ?string $reason = null,
        array $metadata = [],
        ?string $correlationId = null,
    ): AuditLog {
        return AuditLog::create([
            'actor_user_id' => $actor?->getKey(),
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => (string) $resourceId,
            'outcome' => $outcome,
            'reason' => $reason,
            'correlation_id' => $correlationId ?? $this->correlationId(),
            'metadata_redacted' => $metadata === [] ? null : $this->redact($metadata),
        ]);
    }

    private function correlationId(): string
    {
        if (app()->bound('request')) {
            $requestId = request()->attributes->get(RequestCorrelationId::ATTRIBUTE);

            if (is_string($requestId) && $requestId !== '') {
                return $requestId;
            }
        }

        return (string) Str::uuid();
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @return array<array-key, mixed>
     */
    private function redact(array $metadata): array
    {
        $clean = [];

        foreach ($metadata as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $clean[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $clean[$key] = $this->redact($value);
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $clean[$key] = $value;
            } elseif (is_string($value)) {
                $clean[$key] = mb_substr($value, 0, 255);
            } else {
                $clean[$key] = self::REDACTED;
            }
        }

        return $clean;
    }
}
