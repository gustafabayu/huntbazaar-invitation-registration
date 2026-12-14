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

    <form method="POST" action="{{ route('admin.logout') }}">
        @csrf
        <button type="submit">Logout</button>
    </form>
</body>
</html>
