# Docs site

Static site for Elide, rendered from the Markdown in [`/docs`](../docs) plus the root `CHANGELOG.md`, `CONTRIBUTING.md`, `SECURITY.md` and `benchmarks/http.md`. Those files stay the source of truth; edit them, not the site.

```sh
cd site
npm ci
npm run dev     # build and serve on http://localhost:4173
npm run build   # write site/dist
```

- `build.mjs`: page map and sidebar (`NAV`), Markdown rendering, link rewriting and search index. Links to files the site doesn't render go to GitHub.
- `theme/`: landing page, styles and client script (theme toggle, copy buttons, `/` or ⌘K search).
- `public/brand/`: logo, mark, favicon and social card.

Deployed by `.github/workflows/pages.yml` on pushes to `main`. In repository settings, set **Pages → Source** to **GitHub Actions** The site lives at **https://0x15f.github.io/elide/** (GitHub Pages); `SITE_URL` defaults to that and can be overridden with a repository variable.

## Brand

The mark is an **E** with its middle arm elided down to a single dot.

| Token | Value |
| --- | --- |
| Ink | `#0E0F12` |
| Paper | `#F4F2EC` |
| Signal | `#FF5F1F` |
| Type | Inter Display Bold (wordmark), Inter, JetBrains Mono |

**Ellie** (`ellie.svg`) is the mascot: an original character with a black bob, a hairpin shaped like the logo's orange square, and an ellipsis speech bubble. She peeks over the terminal on the landing page and fronts the 404 page.

Use `logo.svg` / `mark.svg` on light backgrounds, `logo-dark.svg` / `mark-dark.svg` on dark, and `mark-auto.svg` where the background follows the system theme.
