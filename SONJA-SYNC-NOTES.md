# Sonja gallery update notes

Reusable upstream modules are in `gallery/`, `comments/`, `auth/`, and `admin-modal.js`.

Aurora-specific items that must be preserved during future merges:

- `/header.php`, `/footer.php`, `/styles.css`, and Aurora page layout
- `/gallery/albums/` and `/gallery/data/`
- `/comments/data/`
- `AURORA_*` environment-variable names and the `aurora_session` cookie
- `/gallery/index.php` Aurora heading artwork
- `/tools/create-admin.php`
- Aurora domain, titles, navigation, colors, and wording

Before each merge, back up the three data locations documented in `AURORA-SETUP.md`. Compare the new source against the current modules and port feature changes selectively; do not replace the Aurora modules wholesale.
