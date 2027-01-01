<?php

namespace App\Console\Commands;

use App\Models\Invitation;
use App\Services\InvitationStatusService;
use App\Support\RegistrationDeadline;
use Illuminate\Console\Command;
use RuntimeException;

class ExpireInvitationsCommand extends Command
{
    protected $signature = 'huntbazaar:expire-invitations';

    protected $description = 'Mark unregistered invitations as EXPIRED once the registration deadline is reached';

    public function handle(InvitationStatusService $statuses): int
    {
        try {
            $deadline = RegistrationDeadline::resolve();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (now()->lt($deadline)) {
            $this->info('Registration deadline has not been reached. No invitations expired.');

            return self::SUCCESS;
        }

        $expired = 0;

        Invitation::query()
            ->whereHas('status', fn ($query) => $query->whereIn('code', ['PENDING_SEND', 'SENT', 'OPENED']))
            ->chunkById(100, function ($invitations) use ($statuses, &$expired): void {
                foreach ($invitations as $invitation) {
                    $updated = $statuses->markExpired($invitation)->load('status');

                    if ($updated->status->code === 'EXPIRED') {
                        $expired++;
                    }
                }
            });

        $this->info("Expired {$expired} invitation(s).");

        return self::SUCCESS;
    }
}
