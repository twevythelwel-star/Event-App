<div>
    <!-- Waste no more time arguing what a good man should be, be one. - Marcus Aurelius -->
</div>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Promotional email preferences · EventBite</title>
</head>
<body>
    <main>
        <h1>Unsubscribe from promotional messages</h1>
        <p>Confirm to turn off EventBite promotional emails and texts for this account. Order receipts, ticket delivery, payment decisions, and pickup updates will continue.</p>
        <form method="post" action="{{ $actionUrl }}">
            @csrf
            <button type="submit">Unsubscribe from promotions</button>
        </form>
    </main>
</body>
</html>
