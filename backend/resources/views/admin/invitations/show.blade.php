<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invitation Detail - HUNTBAZAAR</title>
</head>
<body>
    <h1>Invitation Detail</h1>

    <p>
        <a href="{{ route('admin.dashboard') }}">Back to dashboard</a>
        <a href="{{ route('admin.invitations.index') }}">Back to invitation list</a>
    </p>

    @php
        $timezone = \App\Support\EventConfiguration::timezone();
        $formatTime = static function ($value) use ($timezone): string {
            return $value?->copy()->timezone($timezone)->format('Y-m-d H:i:s') ?? 'Not recorded';
        };
    @endphp

    <h2>Invitation</h2>

    <dl>
        <dt>Invitee email</dt>
        <dd>{{ $invitation->email }}</dd>

        <dt>Invitation status</dt>
        <dd>{{ $invitation->status->label }}</dd>

        <dt>Invited by</dt>
        <dd>{{ $invitation->invitedBy->name }} ({{ $invitation->invitedBy->email }})</dd>

        <dt>Created at</dt>
        <dd>{{ $formatTime($invitation->created_at) }}</dd>

        <dt>First sent at</dt>
        <dd>{{ $formatTime($invitation->first_sent_at) }}</dd>

        <dt>Last sent at</dt>
        <dd>{{ $formatTime($invitation->last_sent_at) }}</dd>

        <dt>First accessed at</dt>
        <dd>{{ $formatTime($invitation->first_accessed_at) }}</dd>

        <dt>Registered at</dt>
        <dd>{{ $formatTime($invitation->registered_at) }}</dd>

        @if ($invitation->registration)
            <dt>Registration code</dt>
            <dd>{{ $invitation->registration->registration_code }}</dd>
        @endif

        <dt>Expired at</dt>
        <dd>{{ $formatTime($invitation->expired_at) }}</dd>

        <dt>Revoked at</dt>
        <dd>{{ $formatTime($invitation->revoked_at) }}</dd>
    </dl>

    <h2>Delivery history</h2>

    <p>Timestamps are shown in {{ $timezone }}.</p>

    @if ($invitation->emailDeliveries->isEmpty())
        <p>No delivery records yet.</p>
    @else
        <table>
            <caption>Invitation email delivery history</caption>
            <thead>
                <tr>
                    <th scope="col">Recipient</th>
                    <th scope="col">Message</th>
                    <th scope="col">Status</th>
                    <th scope="col">Attempts</th>
                    <th scope="col">Scheduled at</th>
                    <th scope="col">Last attempt</th>
                    <th scope="col">Accepted at</th>
                    <th scope="col">Provider message ID</th>
                    <th scope="col">Safe error code</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invitation->emailDeliveries as $delivery)
                    <tr>
                        <td>{{ $delivery->recipient_email_snapshot }}</td>
                        <td>{{ $delivery->message_type }}</td>
                        <td>{{ $delivery->status->label }}</td>
                        <td>{{ $delivery->attempt_count }}</td>
                        <td>{{ $formatTime($delivery->scheduled_at) }}</td>
                        <td>{{ $formatTime($delivery->last_attempt_at) }}</td>
                        <td>{{ $formatTime($delivery->sent_at) }}</td>
                        <td>{{ $delivery->provider_message_id ?? 'Not available' }}</td>
                        <td>{{ $delivery->last_error_code ?? 'None' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Timeline</h2>

    <p>Key invitation events.</p>

    <ul>
        <li><strong>Created:</strong> {{ $formatTime($invitation->created_at) }}</li>
        @if ($invitation->first_sent_at)
            <li><strong>First sent:</strong> {{ $formatTime($invitation->first_sent_at) }}</li>
        @endif
        @if ($invitation->last_sent_at)
            <li><strong>Last sent:</strong> {{ $formatTime($invitation->last_sent_at) }}</li>
        @endif
        @if ($invitation->first_accessed_at)
            <li><strong>First accessed:</strong> {{ $formatTime($invitation->first_accessed_at) }}</li>
        @endif
        @if ($invitation->registered_at)
            <li><strong>Registered:</strong> {{ $formatTime($invitation->registered_at) }}</li>
        @endif
        @if ($invitation->expired_at)
            <li><strong>Expired:</strong> {{ $formatTime($invitation->expired_at) }}</li>
        @endif
        @if ($invitation->revoked_at)
            <li><strong>Revoked:</strong> {{ $formatTime($invitation->revoked_at) }}</li>
        @endif
    </ul>

    <h2>Audit events</h2>

    @if ($auditLogs->isEmpty())
        <p>No audit events recorded yet.</p>
    @else
        <table>
            <caption>Audit events for this invitation</caption>
            <thead>
                <tr>
                    <th scope="col">Time</th>
                    <th scope="col">Action</th>
                    <th scope="col">Outcome</th>
                    <th scope="col">Actor</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Correlation ID</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($auditLogs as $log)
                    <tr>
                        <td>{{ $formatTime($log->created_at) }}</td>
                        <td>{{ $log->action }}</td>
                        <td>{{ $log->outcome }}</td>
                        <td>{{ $log->actor?->name ?? 'System' }}</td>
                        <td>{{ $log->reason ?? 'None' }}</td>
                        <td>{{ $log->correlation_id }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
