<?php

namespace App\Services;

use App\Exceptions\InvalidInvitationTransitionException;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use Illuminate\Support\Facades\DB;

/**
 * Owns invitation lifecycle transitions per PRD §9.1. Statuses are resolved by
 * stable code; each transition runs in a transaction with a row lock.
 */
class InvitationStatusService
{
    private const NON_TERMINAL = ['PENDING_SEND', 'SENT', 'OPENED'];

    private const TERMINAL = ['REGISTERED', 'EXPIRED', 'REVOKED'];

    public function markSent(Invitation $invitation): Invitation
    {
        return $this->transition($invitation, ['PENDING_SEND'], 'SENT', function (Invitation $current): void {
            $now = now();
            $current->first_sent_at ??= $now;
            $current->last_sent_at = $now;
        });
    }

    public function markOpened(Invitation $invitation): Invitation
    {
        return $this->transition($invitation, ['SENT', 'OPENED'], 'OPENED', function (Invitation $current, string $from): void {
            if ($from === 'OPENED') {
                return;
            }

            $current->first_accessed_at ??= now();
        }, skipWhenSame: true);
    }

    public function markRegistered(Invitation $invitation): Invitation
    {
        return $this->transition($invitation, ['SENT', 'OPENED'], 'REGISTERED', function (Invitation $current): void {
            $current->registered_at = now();
        });
    }

    public function markExpired(Invitation $invitation): Invitation
    {
        return DB::transaction(function () use ($invitation): Invitation {
            $current = $this->lock($invitation);
            $from = $this->statusCode($current);

            if ($from === 'REGISTERED' || $from === 'EXPIRED' || $from === 'REVOKED') {
                return $current;
            }

            if (! in_array($from, self::NON_TERMINAL, true)) {
                throw new InvalidInvitationTransitionException($from, 'EXPIRED');
            }

            $target = $this->statusId('EXPIRED');
            $current->status_id = $target;
            $current->expired_at = now();
            $current->save();

            return $current;
        });
    }

    public function revoke(Invitation $invitation): Invitation
    {
        return $this->transition($invitation, self::NON_TERMINAL, 'REVOKED', function (Invitation $current): void {
            $current->revoked_at = now();
        });
    }

    /**
     * @param  array<int, string>  $allowedFrom
     */
    private function transition(
        Invitation $invitation,
        array $allowedFrom,
        string $toCode,
        callable $apply,
        bool $skipWhenSame = false,
    ): Invitation {
        return DB::transaction(function () use ($invitation, $allowedFrom, $toCode, $apply, $skipWhenSame): Invitation {
            $current = $this->lock($invitation);
            $from = $this->statusCode($current);

            if ($skipWhenSame && $from === $toCode) {
                return $current;
            }

            if (! in_array($from, $allowedFrom, true)) {
                throw new InvalidInvitationTransitionException($from, $toCode);
            }

            $current->status_id = $this->statusId($toCode);
            $apply($current, $from);
            $current->save();

            return $current;
        });
    }

    private function lock(Invitation $invitation): Invitation
    {
        return Invitation::query()->lockForUpdate()->findOrFail($invitation->getKey());
    }

    private function statusCode(Invitation $invitation): string
    {
        return (string) InvitationStatus::query()
            ->whereKey($invitation->status_id)
            ->value('code');
    }

    private function statusId(string $code): int
    {
        $id = InvitationStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \RuntimeException("Invitation status {$code} is not seeded.");
        }

        return (int) $id;
    }
}
