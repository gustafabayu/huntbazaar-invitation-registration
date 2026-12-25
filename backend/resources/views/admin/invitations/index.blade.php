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

        <form method="GET" action="{{ route('admin.invitations.index') }}" id="invitation-filter-form">
            <div>
                <label for="search-email">Search by email</label>
                <input id="search-email" name="email" type="search" placeholder="Invitee email…">
            </div>
            <div>
                <label for="filter-status">Filter by status</label>
                <select id="filter-status" name="status">
                    <option value="">All statuses</option>
                    <option value="PENDING_SEND">PENDING_SEND</option>
                    <option value="OPENED">OPENED</option>
                    <option value="REGISTERED">REGISTERED</option>
                    <option value="EXPIRED">EXPIRED</option>
                    <option value="REVOKED">REVOKED</option>
                </select>
            </div>
            <button type="submit">Apply filter</button>
            <a href="{{ route('admin.invitations.index') }}">Clear</a>
        </form>

        @php
            $timezone = \App\Support\EventConfiguration::timezone();
            $formatTime = static function ($value) use ($timezone): string {
                return $value?->copy()->timezone($timezone)->format('Y-m-d H:i:s') ?? 'Not recorded';
            };
        @endphp

        <p>Timestamps are shown in {{ $timezone }}.</p>

        @if ($invitations->isEmpty())
            <p>No invitations yet. <a href="{{ route('admin.dashboard') }}">Create the first invitation</a>.</p>
        @else
            <div style="overflow-x: auto;">
                <table id="invitations-table">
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

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const form = document.getElementById('invitation-filter-form');

            function getQueryParam(name) {
                const urlParams = new URLSearchParams(window.location.search);
                return urlParams.get(name) || '';
            }

            function filterRows() {
                const emailFilter = getQueryParam('email').toLowerCase();
                const statusFilter = getQueryParam('status').toLowerCase();

                const rows = document.querySelectorAll('#invitations-table tbody tr');

                rows.forEach(function (row) {
                    const emailCell = row.cells[0] ? row.cells[0].textContent.toLowerCase() : '';
                    const statusCell = row.cells[1] ? row.cells[1].textContent.toLowerCase() : '';

                    const emailMatch = emailFilter === '' || emailCell.includes(emailFilter);
                    const statusMatch = statusFilter === '' || statusCell.includes(statusFilter);

                    row.style.display = (emailMatch && statusMatch) ? '' : 'none';
                });
            }

            if (form) {
                form.addEventListener('submit', function (e) {
                    // Form submits normally; URL updates and JS filters rows
                });
            }

            filterRows();
        });
    </script>
</body>
</html>
