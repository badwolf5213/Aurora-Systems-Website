<?php
$pageTitle = 'Gallery Comment Terms - Aurora';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Terms and behavior expectations for gallery comments on Aurora.">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
        <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
</head>
<body>

<?php require dirname(__DIR__) . '/header.php'; ?>

<main class="site-main">
    <section class="section">
        <div class="container narrow">
            <h1 class="center-text">Gallery Comment Terms</h1>

            <p>Gallery comments are here for discussion about the photos, projects, techniques, materials, displays, and the stories or details connected to them.</p>

            <h2>Behavior</h2>
            <p>Keep comments reasonably related to the photo or album. Questions, suggestions, corrections, constructive criticism, and simple appreciation are welcome. Harassment, threats, hate speech, personal attacks, doxxing, impersonation, spam, and deliberately disruptive behavior are not.</p>

            <h2>Accounts</h2>
            <p>Commenting uses the Aurora onsite reader account system. Account information used by that system is handled separately from the gallery comment database. The gallery stores the comment, its associated photo, voting or reaction activity, and the account identifier needed to associate that activity with the signed-in reader.</p>

            <h2>Photo Reactions and Voting</h2>
            <p>Likes and dislikes apply to the photo itself. Upvotes and downvotes apply to individual comments. These controls are intended as lightweight feedback and should not be used to harass or target another commenter.</p>

            <h2>Moderation</h2>
            <p>Aurora may hide or remove comments, limit disruptive activity, or block an account from commenting when necessary to keep gallery discussion useful and civil.</p>

            <h2>Ownership and Use</h2>
            <p>Photos and other gallery content remain the property of their respective copyright holder. Posting a comment does not grant ownership of, licensing rights to, or permission to reuse gallery images.</p>

            <h2>Agreement</h2>
            <p>By accepting these terms and posting comments or reactions, you agree to follow these behavior expectations. The site may require acceptance again if these terms materially change.</p>
        </div>
    </section>
</main>

<?php require dirname(__DIR__) . '/footer.php'; ?>

</body>
</html>
