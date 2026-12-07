# Panel Forge

AI comic book creator for WordPress, served as its own page at yoursite.com/forge: keep a series bible, let Claude write the issue and page prompts, draw pages with Google's Nano Banana image models using your reference art, review and redraw pages, and build the PDF. Ships with The Otternauts bible and Issue 1 (prompts and finished art) as a sample. Logins for collaborators are managed on the People screen.

See [readme.txt](readme.txt) for setup and the full workflow.

## Releasing an update

1. Make your changes.
2. Raise the version in `panel-forge.php` in both places: the `Version:` header and `PF_VERSION`.
3. Commit and push to `main`.

On every push to `main`, the Release workflow reads the version. If there is no release for it yet, it builds `panel-forge.zip` and publishes release `vX.Y.Z` with it. Pushes that don't change the version publish nothing. Each WordPress site with Panel Forge checks for new releases every 12 hours (or right away with **Settings → Check for updates now** on the /forge page) and installs them automatically when auto-update is on.

The repository is public, so sites update from its releases without a token. (A token field under Settings is kept, optional, in case the repository is made private again.)
