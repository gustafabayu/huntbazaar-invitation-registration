<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invitation List - HUNTBAZAAR</title>
</head>
<body>
    <main>
        <h1>Invitation List</h1>

        <p><a href="{{ route('admin.dashboard') }}">Back to dashboard</a></p>

        @php
            $timezone = config('huntbazaar.event.timezone');
            $formatTime = static function ($value) use ($timezone): string {
                return $value?->copy()->timezone($timezone)->format('Y-m-d H:i:s') ?? 'Not recorded';
            };
        @endphp

        <p>Timestamps are shown in {{ $timezone }}.</p>

        @if ($invitations->isEmpty())
            <p>No invitations yet. <a href="{{ route('admin.dashboard') }}">Create the first invitation</a>.</p>
        @else
            <div style="overflow-x: auto;">
                <table>
                    <caption>All invitations</caption>
                    <thead>
                        <tr>
                            <th scope="col">Invitee email</th>
                            <th scope="col">Invitation status</th>
                            <th scope="col">Created at</th>
                            <th scope="col">First sent at</th>
                            <th scope="col">Last sent at</th>
                            <th scope="col">First accessed at</th>
                            <th scope="col">Registered at</th>
                            <th scope="col">Registration code</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invitations as $invitation)
                            <tr>
                                <th scope="row">
                                    <a href="{{ route('admin.invitations.show', $invitation) }}">{{ $invitation->email }}</a>
                                </th>
                                <td>{{ $invitation->status->label }}</td>
                                <td>{{ $formatTime($invitation->created_at) }}</td>
                                <td>{{ $formatTime($invitation->first_sent_at) }}</td>
                                <td>{{ $formatTime($invitation->last_sent_at) }}</td>
                                <td>{{ $formatTime($invitation->first_accessed_at) }}</td>
                                <td>{{ $formatTime($invitation->registered_at) }}</td>
                                <td>{{ $invitation->registration?->registration_code ?? 'Not available' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </main>
</body>
</html>
