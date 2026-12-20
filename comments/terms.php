<?php
$pageTitle = 'Reader Comment Terms - Aurora';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Terms and behavior expectations for reader comments on Aurora.">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
</head>
<body>

<?php require dirname(__DIR__) . '/header.php'; ?>

<main class="site-main">
    <section class="section">
        <div class="container narrow">
            <h1 class="center-text">Reader Comment Terms</h1>

            <p>Reader comments are here to make discussion useful, especially while advance reader copies are being reviewed.</p>

            <h2>Behavior</h2>
            <p>Keep comments about the writing, story, continuity, characters, clarity, pacing, worldbuilding, or your reading experience. Disagreement is fine. Harassment, threats, hate speech, personal attacks, doxxing, impersonation, spam, and deliberately disruptive behavior are not.</p>

            <h2>Accounts</h2>
            <p>Commenting requires signing in through an approved identity provider. Aurora stores the provider account identifier, display name, available email address, comments, and the time each comment was submitted. Passwords from Google or Facebook are never sent to or stored by Aurora.</p>

            <h2>Moderation</h2>
            <p>Aurora may hide or remove comments, resolve discussion threads, or block an account from commenting when necessary to keep discussion useful and safe.</p>

            <h2>ARC Feedback</h2>
            <p>Feedback may be used to correct, revise, or improve the manuscript. Posting a comment does not give the commenter ownership of the manuscript or any resulting revision.</p>

            <h2>Agreement</h2>
            <p>By accepting these terms and posting comments, you agree to follow these behavior expectations. The site may require acceptance again if these terms materially change.</p>
        </div>
    </section>
</main>

<?php require dirname(__DIR__) . '/footer.php'; ?>

</body>
</html>
