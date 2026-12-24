# Press

Blog package for Sportsman and Phenom. Branch `master`, released by tag. Tests: `vendor/bin/phpunit` (the `integration` group calls the live GitHub API and is excluded).

- `posts.body` is derived: `press:process` rebuilds it from the source. Edit the source, not the row.
- `@imagin(...)` stays literal in the stored body and is expanded per request. Never store image markup or Blade-render a body.
- Shortcode attribute names aren't escaped, so the key list in `ImaginShortcode` is a security boundary.
- `imagin` and `anthropic-ai/sdk` are optional. Never move either to `require`.
- `auth` middleware runs before `EnsureUserIsEditor`. An empty editor list locks everyone out.
- In views use `Press::path()`, never `config('press.path')`.
- Takeaways are stored as a JSON string on purpose. Read them through `AIContent::takeaways()`.
- Don't remove Parsedown, the autolinker or raw HTML support. `?preview` is ungated until Victor decides.
- New blog, in order: `press:parser-diff`, `press:normalize-source`, switch the parser, `press:process`.

`PRESS_BRIEFING.md` holds the reasoning up to v1.1.0. Check its facts against the code.
