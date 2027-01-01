<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - HUNTBAZAAR</title>
</head>
<body>
    <h1>Admin Dashboard</h1>

    <p>Signed in as {{ auth()->user()->name }} ({{ auth()->user()->email }})</p>

    <p><a href="{{ route('admin.invitations.index') }}">Invitation list</a></p>

    <section aria-labelledby="invitation-summary-heading">
        <h2 id="invitation-summary-heading">Invitation summary</h2>

        <dl>
            <dt>Total invitations</dt>
            <dd>{{ $metrics['total'] }}</dd>
            <dt>Pending send</dt>
            <dd>{{ $metrics['pending_send'] }}</dd>
            <dt>Sent</dt>
            <dd>{{ $metrics['sent'] }}</dd>
            <dt>Opened</dt>
            <dd>{{ $metrics['opened'] }}</dd>
            <dt>Registered</dt>
            <dd>{{ $metrics['registered'] }}</dd>
            <dt>Expired</dt>
            <dd>{{ $metrics['expired'] }}</dd>
            <dt>Revoked</dt>
            <dd>{{ $metrics['revoked'] }}</dd>
            <dt>Delivery failures</dt>
            <dd>{{ $metrics['delivery_failures'] }}</dd>
        </dl>

        <p>Opened counts any invitation-link access, which may include an email scanner prefetch.</p>
    </section>

    <form method="POST" action="{{ route('admin.logout') }}">
        @csrf
        <button type="submit">Logout</button>
    </form>

    <h2>Create Invitation</h2>

    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('admin.invitations.store') }}">
        @csrf

        <label for="email">Invitee email</label>
        <input type="email" id="email" name="email" value="{{ old('email') }}" required>

        <button type="submit">Send Invitation</button>
    </form>
</body>
</html>
