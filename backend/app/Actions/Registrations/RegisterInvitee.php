<?php

namespace App\Actions\Registrations;

use App\Exceptions\AlreadyRegisteredException;
use App\Exceptions\RegistrationDeadlinePassedException;
use App\Jobs\SendThankYouEmail;
use App\Models\Designer;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Notification;
use App\Models\NotificationStatus;
use App\Models\Registration;
use App\Services\AuditLogger;
use App\Services\InvitationTokenService;
use App\Services\RegistrationCodeGenerator;
use App\Support\RegistrationDeadline;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RegisterInvitee
{
    private const MAX_CODE_ATTEMPTS = 10;

    public function __construct(
        private readonly InvitationTokenService $tokens,
        private readonly RegistrationCodeGenerator $codes,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Atomically register an invitee: create the registration, attach the
     * chosen designer pivots, mark the invitation token write-used, transition
     * the invitation to REGISTERED, and create one logical notification
     * outbox record — all in a single transaction with no partial state.
     *
     * @param  array{full_name: string, birth_date: string, gender_option_id: int, designers: list<int>}  $validated
     */
    public function handle(Invitation $invitation, array $validated): Registration
    {
        return DB::transaction(function () use ($invitation, $validated) {
            // Pessimistically lock the invitation row so concurrent registration
            // requests for the same invitation serialize instead of both passing
            // the already-registered check. REG-008.
            $invitation = Invitation::where('id', $invitation->getKey())
                ->with(['status', 'registration'])
                ->lockForUpdate()
                ->firstOrFail();

            // Recheck: invitation must be open and not already registered.
            if ($invitation->registration !== null) {
                throw new AlreadyRegisteredException($invitation->email);
            }

            $statusCode = $invitation->status->code;
            if (! in_array($statusCode, ['SENT', 'OPENED'], true)) {
                throw new RuntimeException('Invitation is not open for registration.');
            }

            // Recheck the registration deadline server-side.
            $deadline = RegistrationDeadline::resolve();
            if ($deadline->lte(now())) {
                throw new RegistrationDeadlinePassedException;
            }

            // Recheck that the chosen lookup values are active and known.
            $gender = GenderOption::query()
                ->where('id', $validated['gender_option_id'])
                ->where('is_active', true)
                ->first();
            if ($gender === null) {
                throw new RuntimeException('Gender option is not active or does not exist.');
            }

            $designerIds = array_values(array_unique($validated['designers'] ?? []));
            $designers = Designer::query()
                ->whereIn('id', $designerIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id');
            if ($designers->count() !== count($designerIds)) {
                throw new RuntimeException('One or more designers are not active or do not exist.');
            }

            $registeredStatus = InvitationStatus::query()->where('code', 'REGISTERED')->first();
            if ($registeredStatus === null) {
                throw new RuntimeException('Registration status lookup is not seeded.');
            }

            $now = now();

            // Generate a unique registration code with retry on collision.
            $registration = null;
            for ($attempt = 1; $attempt <= self::MAX_CODE_ATTEMPTS; $attempt++) {
                try {
                    $registration = Registration::create([
                        'invitation_id' => $invitation->getKey(),
                        'registration_code' => $this->codes->generate(),
                        'full_name' => $validated['full_name'],
                        'birth_date' => $validated['birth_date'],
                        'gender_option_id' => $gender->getKey(),
                        'registered_at' => $now,
                    ]);
                    break;
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }
            if ($registration === null) {
                // Could not create a unique registration — the invitation is
                // effectively taken (registration_code exhaustion or an
                // invitation_id unique violation from a lost race).
                throw new AlreadyRegisteredException($invitation->email);
            }

            // Attach the chosen designer pivots.
            foreach ($designers as $designer) {
                $registration->designers()->attach($designer->getKey());
            }

            // Mark the invitation token write-used. Reject if already used/revoked.
            $token = $invitation->tokens()->whereNull('used_at')->whereNull('revoked_at')->first();
            if ($token === null) {
                throw new RuntimeException('Invitation token is already used or revoked.');
            }
            $token->fill(['used_at' => $now])->save();

            // Transition the invitation to REGISTERED.
            $invitation->fill([
                'status_id' => $registeredStatus->getKey(),
                'registered_at' => $now,
            ])->save();

            // Create one logical notification/outbox record (SCHEDULED).
            $scheduledStatus = NotificationStatus::query()->where('code', 'SCHEDULED')->first();
            if ($scheduledStatus === null) {
                throw new RuntimeException('Notification status lookup is not seeded.');
            }

            $scheduledAt = now()->addSeconds(
                (int) config('huntbazaar.notification.thank_you_delay_seconds', 3600)
            );

            $notification = Notification::create([
                'registration_id' => $registration->getKey(),
                'status_id' => $scheduledStatus->getKey(),
                'channel' => 'EMAIL',
                'template_key' => 'thank-you',
                'recipient_email_snapshot' => $invitation->email,
                'deduplication_key' => sprintf(
                    'huntbazaar:registration:%d:thank-you',
                    $registration->getKey()
                ),
                'scheduled_at' => $scheduledAt,
                'attempt_count' => 0,
            ]);

            SendThankYouEmail::dispatch($notification->getKey())->delay($scheduledAt);

            $this->audit->record(
                null,
                'registration.create',
                'registration',
                $registration->getKey(),
                'SUCCESS',
                metadata: ['invitation_id' => $invitation->getKey()],
            );

            return $registration->fresh();
        });
    }
}
