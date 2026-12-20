<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();
$embedded = (string) ($_GET['embed'] ?? '') === '1';
$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    header('Location: /gallery/admin/login.php' . ($embedded ? '?embed=1' : ''));
    exit;
}

$pageTitle = 'Gallery Upload Manager';
$csrf = (string) ($_SESSION['csrf'] ?? '');
$albums = gallery_all_albums();
$uploadMax = (string) ini_get('upload_max_filesize');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora gallery upload administration.">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
        <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
</head>
<body class="<?= $embedded ? 'admin-embedded' : '' ?>">
<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/header.php'; } ?>

<main class="site-main">
    <section class="section gallery-admin-section">
        <div class="container gallery-admin-container">
            <div class="gallery-admin-header">
                <div>
                    <h1>Gallery Upload Manager</h1>
                    <p>Create an album or add photos to an existing one.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <a href="/gallery/">Gallery</a>
                </div>
            </div>

            <div id="gallery-upload-app"
                 class="gallery-upload-app"
                 data-api="/gallery/admin/upload-api.php"
                 data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"
                 data-upload-max="<?= htmlspecialchars($uploadMax, ENT_QUOTES, 'UTF-8') ?>">

                <section id="gallery-upload-stage-select" class="gallery-upload-panel" aria-labelledby="gallery-upload-stage-select-title">
                    <h2 id="gallery-upload-stage-select-title">1. Album and Photos</h2>

                    <div class="gallery-upload-mode" role="radiogroup" aria-label="Album mode">
                        <label>
                            <input type="radio" name="album_mode" value="new" checked>
                            Create a new album
                        </label>
                        <label>
                            <input type="radio" name="album_mode" value="existing">
                            Add to an existing album
                        </label>
                    </div>

                    <div id="gallery-upload-new-album-fields" class="gallery-upload-fields">
                        <label>
                            Album name
                            <input id="gallery-upload-album-title" type="text" maxlength="120" autocomplete="off" placeholder="Example: M79 Blooper">
                        </label>
                        <label>
                            Album description
                            <textarea id="gallery-upload-album-description" rows="4" maxlength="4000" placeholder="Describe this album..."></textarea>
                        </label>
                    </div>

                    <div id="gallery-upload-existing-album-fields" class="gallery-upload-fields" hidden>
                        <label>
                            Album
                            <select id="gallery-upload-existing-album">
                                <option value="">Choose an album</option>
                                <?php foreach ($albums as $album): ?>
                                    <?php $depth = max(0, (int) ($album['depth'] ?? 0)); ?>
                                    <option value="<?= htmlspecialchars((string) $album['slug'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= str_repeat('&nbsp;&nbsp;&nbsp;', $depth) ?><?= $depth > 0 ? '&#8627;&nbsp;' : '' ?><?= htmlspecialchars((string) $album['title'], ENT_QUOTES, 'UTF-8') ?> (<?= (int) $album['count'] ?> photos)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            Album description
                            <textarea id="gallery-upload-existing-description" rows="4" maxlength="4000" placeholder="Current description will load when you choose an album."></textarea>
                        </label>
                    </div>

                    <div class="gallery-admin-card gallery-upload-webp-card">
                        <h3>WebP conversion</h3>
                        <label><input id="gallery-upload-convert-webp" type="checkbox" checked> Convert uploaded images to WebP</label>
                        <p>JPEG, PNG, and GIF uploads are converted on the server. The Gallery serves the WebP copy.</p>
                        <div class="gallery-upload-mode" role="radiogroup" aria-label="Original upload handling">
                            <label><input type="radio" name="gallery_upload_original_policy" value="delete" checked> Delete original after conversion</label>
                            <label><input type="radio" name="gallery_upload_original_policy" value="keep"> Keep original in protected storage</label>
                        </div>
                    </div>

                    <div id="gallery-upload-dropzone" class="gallery-upload-dropzone" tabindex="0" role="button" aria-label="Choose photos or drag and drop photos here">
                        <input id="gallery-upload-file-input" type="file" accept="image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp" multiple hidden>
                        <strong>Drop photos here</strong>
                        <span>or click to choose files</span>
                        <small>JPG, JPEG, PNG, GIF, or WebP. Server per-file limit: <?= htmlspecialchars($uploadMax, ENT_QUOTES, 'UTF-8') ?>.</small>
                    </div>

                    <div id="gallery-upload-selection" class="gallery-upload-selection" hidden>
                        <div class="gallery-upload-selection-heading">
                            <strong id="gallery-upload-selection-count">0 photos selected</strong>
                            <button id="gallery-upload-clear" class="comments-text-action" type="button">Clear selection</button>
                        </div>
                        <div id="gallery-upload-file-list" class="gallery-upload-file-list"></div>
                    </div>

                    <div class="gallery-upload-actions">
                        <button id="gallery-upload-start" class="comment-submit-button" type="button">Upload Photos</button>
                    </div>
                    <div class="gallery-upload-progress-wrap">
                        <div class="gallery-upload-progress-head">
                            <p id="gallery-upload-status" class="comments-status" aria-live="polite"></p>
                            <label class="gallery-upload-autoscroll-toggle"><input id="gallery-upload-auto-scroll" type="checkbox" checked> Auto scroll</label>
                        </div>
                        <progress id="gallery-upload-overall-progress" class="gallery-upload-overall-progress" max="100" value="0" hidden></progress>
                        <small id="gallery-upload-overall-progress-label" class="gallery-upload-overall-progress-label" hidden></small>
                    </div>
                </section>

                <section id="gallery-folder-import" class="gallery-upload-panel gallery-folder-import-panel" aria-labelledby="gallery-folder-import-title">
                    <div class="gallery-upload-stage-header">
                        <div>
                            <h2 id="gallery-folder-import-title">Folder Tree Import</h2>
                            <p>Upload complete directories while preserving their album/subalbum structure.</p>
                        </div>
                        <a href="/gallery/admin/albums.php<?= $embedded ? '?embed=1' : '' ?>">Album Management</a>
                    </div>

                    <div class="gallery-upload-fields">
                        <label>
                            Import beneath
                            <select id="gallery-folder-import-parent">
                                <option value="">Gallery root</option>
                                <?php foreach ($albums as $album): ?>
                                    <option value="<?= htmlspecialchars((string) $album['slug'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars(str_repeat('— ', (int) ($album['depth'] ?? 0)) . (string) $album['title'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>

                    <div class="gallery-admin-card gallery-upload-webp-card">
                        <h3>WebP conversion</h3>
                        <label><input id="gallery-folder-convert-webp" type="checkbox" checked> Convert imported images to WebP</label>
                        <p>Folder imports use the same protected-original behavior as normal uploads.</p>
                        <div class="gallery-upload-mode" role="radiogroup" aria-label="Imported original handling">
                            <label><input type="radio" name="gallery_folder_original_policy" value="delete" checked> Delete original after conversion</label>
                            <label><input type="radio" name="gallery_folder_original_policy" value="keep"> Keep original in protected storage</label>
                        </div>
                    </div>

                    <div id="gallery-folder-dropzone" class="gallery-upload-dropzone gallery-folder-dropzone" tabindex="0" role="button" aria-label="Choose a parent folder or drag and drop one or more folders here">
                        <input id="gallery-folder-input" type="file" accept="image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp" multiple webkitdirectory directory hidden>
                        <strong>Choose a parent folder</strong>
                        <span>then select as many folders as you want in the gallery chooser</span>
                        <small>Or drag one or more folders here. Directory names become albums and subalbums.</small>
                    </div>

                    <div id="gallery-folder-browser" class="gallery-folder-browser" hidden>
                        <div class="gallery-folder-browser-header">
                            <div>
                                <strong id="gallery-folder-browser-title">Folders</strong>
                                <small id="gallery-folder-browser-summary"></small>
                            </div>
                            <div class="gallery-folder-browser-actions">
                                <button id="gallery-folder-select-all" class="comments-text-action" type="button">Select top-level folders</button>
                                <button id="gallery-folder-select-none" class="comments-text-action" type="button">Clear checks</button>
                                <button id="gallery-folder-change-root" class="comments-text-action" type="button">Choose another parent</button>
                            </div>
                        </div>
                        <div id="gallery-folder-tree" class="gallery-folder-tree" role="tree" aria-label="Folders available for import"></div>
                    </div>

                    <div id="gallery-folder-selection" class="gallery-upload-selection" hidden>
                        <div class="gallery-upload-selection-heading">
                            <strong id="gallery-folder-selection-count">0 photos selected</strong>
                            <button id="gallery-folder-clear" class="comments-text-action" type="button">Clear folder selection</button>
                        </div>
                        <div id="gallery-folder-file-list" class="gallery-upload-file-list gallery-folder-file-list"></div>
                    </div>

                    <div class="gallery-upload-actions">
                        <button id="gallery-folder-start" class="comment-submit-button" type="button">Import Folder Tree</button>
                    </div>
                    <div class="gallery-folder-progress-wrap">
                        <div class="gallery-folder-progress-head">
                            <p id="gallery-folder-status" class="comments-status" aria-live="polite"></p>
                            <label class="gallery-folder-autoscroll-toggle"><input id="gallery-folder-auto-scroll" type="checkbox" checked> Auto scroll</label>
                        </div>
                        <progress id="gallery-folder-overall-progress" class="gallery-folder-overall-progress" max="100" value="0" hidden></progress>
                        <small id="gallery-folder-overall-progress-label" class="gallery-folder-overall-progress-label" hidden></small>
                    </div>
                </section>

                <section id="gallery-folder-details" class="gallery-upload-panel" aria-labelledby="gallery-folder-details-title" hidden>
                    <div class="gallery-upload-stage-header">
                        <div>
                            <h2 id="gallery-folder-details-title">Folder Import Photo Details</h2>
                            <p>Review the imported photos exactly like a normal upload: add descriptions and choose a cover for every affected album.</p>
                        </div>
                        <button id="gallery-folder-details-back" class="comments-text-action" type="button">Back to folder import</button>
                    </div>
                    <div id="gallery-folder-details-grid" class="gallery-upload-description-grid"></div>
                    <div class="gallery-upload-actions gallery-upload-actions-final">
                        <button id="gallery-folder-details-save" class="comment-submit-button" type="button">Save Photo Descriptions and Covers</button>
                    </div>
                    <p id="gallery-folder-details-status" class="comments-status" aria-live="polite"></p>
                </section>

                <section id="gallery-upload-stage-details" class="gallery-upload-panel" aria-labelledby="gallery-upload-stage-details-title" hidden>
                    <div class="gallery-upload-stage-header">
                        <div>
                            <h2 id="gallery-upload-stage-details-title">2. Photo Descriptions</h2>
                            <p>Add a description to each uploaded photo and choose the album cover.</p>
                        </div>
                        <button id="gallery-upload-more" class="comments-text-action" type="button">Upload more photos</button>
                    </div>

                    <div id="gallery-upload-description-grid" class="gallery-upload-description-grid"></div>

                    <div class="gallery-upload-actions gallery-upload-actions-final">
                        <button id="gallery-upload-save" class="comment-submit-button" type="button">Save Photo Descriptions</button>
                        <a id="gallery-upload-open-album" class="site-button" href="/gallery/">Open Album</a>
                    </div>
                    <p id="gallery-upload-details-status" class="comments-status" aria-live="polite"></p>
                </section>
            </div>
        </div>
    </section>
</main>

<script src="/gallery/admin/upload.js"></script>
<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
