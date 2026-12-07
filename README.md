# Panel Forge

AI comic book creator for WordPress: keep a series bible, let Claude write the issue and page prompts, draw pages with Google's Nano Banana image models using your reference art, review and redraw pages, and build the PDF. Ships with The Otternauts bible as a sample.

See [readme.txt](readme.txt) for setup and the full workflow.

## Releasing an update

1. Make your changes.
2. Raise the version in `panel-forge.php` in both places: the `Version:` header and `PF_VERSION`.
3. Commit, then tag and push: `git tag v0.3.0 && git push origin main v0.3.0`.

The Release workflow checks the version, builds `panel-forge.zip`, and publishes a GitHub release with it. Each WordPress site with Panel Forge checks for new releases every 12 hours (or right away with **Panel Forge → Settings → Check for updates now**) and installs them automatically when auto-update is on.

Because this repository is private, each site needs a GitHub fine-grained token with read-only **Contents** access to this repository, saved in Panel Forge → Settings.
