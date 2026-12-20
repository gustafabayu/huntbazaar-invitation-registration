<?php

namespace App\Services;

use App\Models\Invitation;
use App\Models\InvitationToken;
use App\Support\IssuedInvitationToken;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Generates and resolves invitation tokens. Only the SHA-256 hash of the raw
 * token is persisted; the raw token is returned once to the caller (TECH-DEC-004).
 */
class InvitationTokenService
{
    private const TOKEN_BYTES = 32;

    private const MAX_ISSUE_ATTEMPTS = 5;

    /** @var callable(): string */
    private $generator;

    public function __construct(?callable $generator = null)
    {
        $this->generator = $generator ?? static fn (): string => self::randomRawToken();
    }

    public function issue(Invitation $invitation, CarbonInterface $expiresAt): IssuedInvitationToken
    {
        $version = ((int) $invitation->tokens()->max('version')) + 1;

        for ($attempt = 1; $attempt <= self::MAX_ISSUE_ATTEMPTS; $attempt++) {
            $rawToken = (string) ($this->generator)();

            $token = new InvitationToken([
                'invitation_id' => $invitation->getKey(),
                'token_hash' => self::hash($rawToken),
                'version' => $version,
                'expires_at' => $expiresAt,
            ]);

            try {
                $token->save();
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            return new IssuedInvitationToken($rawToken, $token);
        }

        throw new RuntimeException('Unable to issue a unique invitation token.');
    }

    public function resolve(string $rawToken): ?InvitationToken
    {
        $token = $this->lookup($rawToken);

        if ($token === null) {
            return null;
        }

        if ($token->used_at !== null || $token->revoked_at !== null) {
            return null;
        }

        if ($token->expires_at->lte(now())) {
            return null;
        }

        return $token;
    }

    public function lookup(string $rawToken): ?InvitationToken
    {
        if ($rawToken === '') {
            return null;
        }

        return InvitationToken::query()
            ->where('token_hash', self::hash($rawToken))
            ->first();
    }

    public function revoke(InvitationToken $token): void
    {
        $token->forceFill(['revoked_at' => now()])->save();
    }

    public static function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public static function randomRawToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }
}
