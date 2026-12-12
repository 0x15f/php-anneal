// Builds the Elide documentation site from the repository's Markdown.
// The Markdown in /docs stays the single source of truth; this script only renders it.
//
//   node build.mjs           -> writes site/dist
//   node build.mjs --serve   -> builds, then serves dist on http://localhost:4173

import { readFile, writeFile, mkdir, rm, cp } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import MarkdownIt from 'markdown-it';
import anchor from 'markdown-it-anchor';
import { createHighlighter } from 'shiki';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const dist = path.join(here, 'dist');
const REPO = 'https://github.com/0x15f/elide';
const BLOB = `${REPO}/blob/main`;
const SITE_URL = (process.env.SITE_URL || '').replace(/\/$/, '');

// ---------------------------------------------------------------------------
// Page map: source Markdown (repo-relative) -> output route (dist-relative dir)
// ---------------------------------------------------------------------------
const NAV = [
  {
    title: 'Guide',
    pages: [
      { src: 'docs/README.md', route: 'docs', title: 'Overview' },
      { src: 'docs/getting-started.md', route: 'docs/getting-started', title: 'Getting started' },
      { src: 'docs/reference.md', route: 'docs/reference', title: 'Technical reference' },
      { src: 'docs/coverage.md', route: 'docs/coverage', title: 'Coverage and roadmap' },
      { src: 'docs/architecture.md', route: 'docs/architecture', title: 'Architecture' },
    ],
  },
  {
    title: 'Experiments',
    pages: [
      { src: 'docs/experiments/http-throughput.md', route: 'docs/experiments/http-throughput', title: 'HTTP throughput' },
      { src: 'docs/experiments/http-confirmation-plan.md', route: 'docs/experiments/http-confirmation-plan', title: 'HTTP confirmation plan' },
      { src: 'benchmarks/http.md', route: 'docs/experiments/socket-harness', title: 'Socket harness' },
      { src: 'docs/experiments/validation-success.md', route: 'docs/experiments/validation-success', title: 'Validation success' },
      { src: 'docs/experiments/cached-application.md', route: 'docs/experiments/cached-application', title: 'Cached application' },
      { src: 'docs/experiments/pure-graphs.md', route: 'docs/experiments/pure-graphs', title: 'Pure graphs' },
      { src: 'docs/experiments/class-attribute-elision.md', route: 'docs/experiments/class-attribute-elision', title: 'Class-attribute elision' },
    ],
  },
  {
    title: 'Project',
    pages: [
      { src: 'CHANGELOG.md', route: 'docs/changelog', title: 'Changelog' },
      { src: 'CONTRIBUTING.md', route: 'docs/contributing', title: 'Contributing' },
      { src: 'SECURITY.md', route: 'docs/security', title: 'Security' },
      { src: 'docs/RELEASING.md', route: 'docs/releasing', title: 'Release policy' },
      { src: 'docs/releases/v0.1.0-alpha.1-draft.md', route: 'docs/releases/v0.1.0-alpha.1-draft', title: 'v0.1.0-alpha.1 (draft)' },
    ],
  },
];
const PAGES = NAV.flatMap((g) => g.pages.map((p) => ({ ...p, group: g.title })));
const ROUTES = new Map(PAGES.map((p) => [p.src, p.route]));
ROUTES.set('README.md', ''); // project README -> landing page

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// GitHub-compatible heading slugs, so existing `file.md#anchor` links keep working.
const slugify = (s) =>
  s.trim().toLowerCase().replace(/<[^>]+>/g, '').replace(/[^\p{L}\p{N}\s_-]/gu, '').replace(/\s/g, '-');

// Relative URL from one route directory to another (works at a domain root or a project subpath).
function rel(fromRoute, toRoute) {
  const from = fromRoute ? fromRoute.split('/') : [];
  const to = toRoute ? toRoute.split('/') : [];
  let i = 0;
  while (i < from.length && i < to.length && from[i] === to[i]) i++;
  const up = from.length - i;
  const down = to.slice(i);
  const out = '../'.repeat(up) + down.map((d) => d + '/').join('');
  return out || './';
}
const asset = (fromRoute, file) => rel(fromRoute, '') + file;

function rewriteHref(href, srcFile, fromRoute) {
  if (/^([a-z]+:|#|\/\/)/i.test(href)) return href;
  const [p, hash] = href.split('#');
  const target = path.posix.normalize(path.posix.join(path.posix.dirname(srcFile), p));
  const frag = hash ? '#' + hash : '';
  if (ROUTES.has(target)) return rel(fromRoute, ROUTES.get(target)) + frag;
  if (target.startsWith('..')) return href;
  // Anything not rendered on the site (raw evidence, source, workflows) links to GitHub.
  const isDir = !path.posix.extname(target);
  return `${REPO}/${isDir ? 'tree' : 'blob'}/main/${target}${frag}`;
}

// ---------------------------------------------------------------------------
// Markdown
// ---------------------------------------------------------------------------
const highlighter = await createHighlighter({
  themes: ['github-light', 'github-dark-dimmed'],
  langs: ['php', 'sh', 'bash', 'shell', 'json', 'yaml', 'ini', 'diff', 'nginx', 'dotenv'],
});
const LANG_ALIAS = { console: 'sh', zsh: 'sh', gitignore: 'text', '': 'text' };

function makeMd() {
  const md = new MarkdownIt({
    html: true,
    linkify: false,
    typographer: false,
    highlight(code, lang) {
      let l = (lang || '').trim().toLowerCase();
      l = LANG_ALIAS[l] ?? l;
      if (!highlighter.getLoadedLanguages().includes(l)) l = 'text';
      const html = highlighter.codeToHtml(code.replace(/\n$/, ''), {
        lang: l,
        themes: { light: 'github-light', dark: 'github-dark-dimmed' },
        defaultColor: false,
      });
      const label = (lang || '').trim() || 'text';
      return `<div class="code" data-lang="${esc(label)}"><button class="copy" type="button" aria-label="Copy code">Copy</button>${html}</div>`;
    },
  });
  md.use(anchor, {
    slugify,
    level: [2, 3, 4],
    permalink: anchor.permalink.linkInsideHeader({ symbol: '#', placement: 'after', class: 'hash', ariaHidden: true }),
  });
  // Wrap tables so wide ones scroll instead of breaking the layout.
  md.renderer.rules.table_open = () => '<div class="table"><table>';
  md.renderer.rules.table_close = () => '</table></div>';
  return md;
}

function renderPage(src, route) {
  const md = makeMd();
  const env = {};
  let raw = '';
  return readFile(path.join(root, src), 'utf8').then((text) => {
    raw = text;
    // Drop the leading H1 (rendered in the page header) and any shortcut line directly under it.
    let body = text.replace(/^# .+\n/, '');
    const h1 = (text.match(/^# (.+)$/m) || [])[1] || '';
    const tokens = md.parse(body, env);
    const toc = [];
    for (let i = 0; i < tokens.length; i++) {
      const t = tokens[i];
      if (t.type === 'link_open') {
        const href = t.attrGet('href');
        if (href) t.attrSet('href', rewriteHref(href, src, route));
        if (/^https?:/.test(t.attrGet('href') || '')) {
          t.attrSet('rel', 'noopener');
        }
      }
      if (t.type === 'inline' && t.children) {
        for (const c of t.children) {
          if (c.type === 'link_open') {
            const href = c.attrGet('href');
            if (href) c.attrSet('href', rewriteHref(href, src, route));
          }
          if (c.type === 'image') {
            const s = c.attrGet('src');
            if (s && !/^[a-z]+:/i.test(s)) c.attrSet('src', `${REPO}/raw/main/${path.posix.normalize(path.posix.join(path.posix.dirname(src), s))}`);
          }
        }
      }
      if (t.type === 'heading_open' && (t.tag === 'h2' || t.tag === 'h3')) {
        const text = tokens[i + 1].content.replace(/`/g, '');
        toc.push({ level: t.tag === 'h2' ? 2 : 3, id: t.attrGet('id'), text });
      }
    }
    const html = md.renderer.render(tokens, md.options, env);
    // Plain-text sections for the search index.
    const sections = [];
    let cur = { id: '', heading: h1, text: '' };
    for (const line of body.split('\n')) {
      const m = line.match(/^#{2,4} (.+)$/);
      if (m) {
        sections.push(cur);
        cur = { id: slugify(m[1].replace(/`/g, '')), heading: m[1].replace(/`/g, ''), text: '' };
      } else cur.text += ' ' + line;
    }
    sections.push(cur);
    return { h1, html, toc, sections, raw };
  });
}

// ---------------------------------------------------------------------------
// Layout
// ---------------------------------------------------------------------------
const MARK = `<svg class="mark" viewBox="0 0 64 64" aria-hidden="true"><path fill="currentColor" d="M14 12h36v10H24v20h26v10H14z"/><rect class="dot" x="36" y="27" width="10" height="10"/></svg>`;
const ICONS = {
  github: `<svg viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27.68 0 1.36.09 2 .27 1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.013 8.013 0 0016 8c0-4.42-3.58-8-8-8z"/></svg>`,
  theme: `<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" d="M12 3a9 9 0 1 0 9 9 7 7 0 0 1-9-9z"/></svg>`,
  search: `<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>`,
  menu: `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>`,
};

function head({ route, title, description }) {
  const a = (f) => asset(route, f);
  const canonical = SITE_URL ? `<link rel="canonical" href="${SITE_URL}/${route ? route + '/' : ''}">` : '';
  const og = SITE_URL ? `${SITE_URL}/brand/og.png` : a('brand/og.png');
  return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${esc(title)}</title>
<meta name="description" content="${esc(description)}">
<meta name="theme-color" content="#0E0F12">
<meta property="og:title" content="${esc(title)}">
<meta property="og:description" content="${esc(description)}">
<meta property="og:image" content="${og}">
<meta name="twitter:card" content="summary_large_image">
${canonical}
<link rel="icon" href="${a('brand/favicon.svg')}" type="image/svg+xml">
<link rel="apple-touch-icon" href="${a('brand/apple-touch-icon.png')}">
<link rel="preload" href="${a('assets/fonts/inter.woff2')}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="${a('assets/style.css')}">
<script>try{var t=localStorage.getItem('elide-theme');if(t)document.documentElement.dataset.theme=t}catch(e){}</script>
</head>`;
}

function topbar(route, active) {
  const a = (r) => rel(route, r);
  return `<header class="topbar">
  <a class="brand" href="${a('')}" aria-label="Elide home">${MARK}<span>elide</span></a>
  <nav class="topnav" aria-label="Primary">
    <a href="${a('docs/getting-started')}"${active === 'guide' ? ' aria-current="page"' : ''}>Docs</a>
    <a href="${a('docs/reference')}"${active === 'reference' ? ' aria-current="page"' : ''}>Reference</a>
    <a href="${a('docs/experiments/http-throughput')}"${active === 'experiments' ? ' aria-current="page"' : ''}>Benchmarks</a>
    <a href="${a('docs/changelog')}"${active === 'changelog' ? ' aria-current="page"' : ''}>Changelog</a>
  </nav>
  <div class="tools">
    <button class="search-btn" type="button" data-search-open aria-label="Search docs">${ICONS.search}<span>Search</span><kbd>/</kbd></button>
    <button class="icon-btn" type="button" data-theme-toggle aria-label="Toggle color theme">${ICONS.theme}</button>
    <a class="icon-btn" href="${REPO}" aria-label="Elide on GitHub">${ICONS.github}</a>
    <button class="icon-btn menu-btn" type="button" data-menu aria-label="Open navigation">${ICONS.menu}</button>
  </div>
</header>`;
}

function searchDialog(route) {
  return `<dialog class="search" data-search data-index="${asset(route, 'search.json')}" data-base="${rel(route, '')}">
  <form method="dialog" class="search-box">${ICONS.search}<input type="search" placeholder="Search the docs" aria-label="Search the docs" autocomplete="off" spellcheck="false"><kbd>esc</kbd></form>
  <ol class="results" role="listbox"></ol>
</dialog>`;
}

function foot(route) {
  return `<footer class="foot">
  <div>${MARK}<span>Elide is experimental and unreleased. MIT license, © Jake Casto.</span></div>
  <nav><a href="${REPO}">GitHub</a><a href="${rel(route, 'docs/security')}">Security</a><a href="${REPO}/blob/main/LICENSE">License</a></nav>
</footer>
${searchDialog(route)}
<script src="${asset(route, 'assets/app.js')}" defer></script>
</body>
</html>`;
}

function sidebar(route) {
  return `<aside class="sidebar" data-sidebar><nav aria-label="Documentation">${NAV.map(
    (g) => `<p class="group">${esc(g.title)}</p><ul>${g.pages
      .map((p) => `<li><a href="${rel(route, p.route)}"${p.route === route ? ' aria-current="page"' : ''}>${esc(p.title)}</a></li>`)
      .join('')}</ul>`,
  ).join('')}</nav></aside>`;
}

function activeTab(page) {
  if (page.group === 'Experiments') return 'experiments';
  if (page.route === 'docs/reference') return 'reference';
  if (page.route === 'docs/changelog') return 'changelog';
  return 'guide';
}

function docPage(page, r, prev, next) {
  const toc = r.toc.length
    ? `<aside class="toc"><p>On this page</p><ul>${r.toc
        .map((t) => `<li class="l${t.level}"><a href="#${esc(t.id)}">${esc(t.text)}</a></li>`)
        .join('')}</ul></aside>`
    : '<aside class="toc"></aside>';
  const pager = `<nav class="pager">${prev ? `<a class="prev" href="${rel(page.route, prev.route)}"><small>Previous</small>${esc(prev.title)}</a>` : '<span></span>'}${
    next ? `<a class="next" href="${rel(page.route, next.route)}"><small>Next</small>${esc(next.title)}</a>` : ''
  }</nav>`;
  const firstPara = (r.raw.replace(/^# .+\n/, '').match(/\n([A-Z][^\n#|`\[]{40,}?\.)/) || [])[1] || 'Elide documentation';
  return `${head({ route: page.route, title: `${r.h1 || page.title} · Elide`, description: firstPara })}
<body class="docs">
${topbar(page.route, activeTab(page))}
<div class="layout">
${sidebar(page.route)}
<main class="content" id="main">
  <p class="eyebrow">${esc(page.group)}</p>
  <h1>${esc(r.h1 || page.title)}</h1>
  <article class="prose">${r.html}</article>
  <p class="edit"><a href="${BLOB}/${page.src}">Edit this page on GitHub</a></p>
  ${pager}
</main>
${toc}
</div>
${foot(page.route)}`;
}

// ---------------------------------------------------------------------------
// Build
// ---------------------------------------------------------------------------
async function build() {
  await rm(dist, { recursive: true, force: true });
  await mkdir(path.join(dist, 'assets/fonts'), { recursive: true });

  await cp(path.join(here, 'public'), dist, { recursive: true });
  await cp(path.join(here, 'theme/style.css'), path.join(dist, 'assets/style.css'));
  await cp(path.join(here, 'theme/app.js'), path.join(dist, 'assets/app.js'));
  const fonts = path.join(here, 'node_modules/@fontsource-variable');
  await cp(path.join(fonts, 'inter/files/inter-latin-wght-normal.woff2'), path.join(dist, 'assets/fonts/inter.woff2'));
  await cp(path.join(fonts, 'jetbrains-mono/files/jetbrains-mono-latin-wght-normal.woff2'), path.join(dist, 'assets/fonts/jetbrains-mono.woff2'));

  const index = [];
  for (let i = 0; i < PAGES.length; i++) {
    const page = PAGES[i];
    if (!existsSync(path.join(root, page.src))) {
      console.warn(`skip (missing): ${page.src}`);
      continue;
    }
    const r = await renderPage(page.src, page.route);
    const html = docPage(page, r, PAGES[i - 1], PAGES[i + 1]);
    await mkdir(path.join(dist, page.route), { recursive: true });
    await writeFile(path.join(dist, page.route, 'index.html'), html);
    for (const s of r.sections) {
      const text = s.text.replace(/```[\s\S]*?```/g, ' ').replace(/[`*_>|#\[\]()]/g, ' ').replace(/\s+/g, ' ').trim();
      if (!text && !s.heading) continue;
      index.push({ p: page.title, r: page.route + '/', a: s.id, h: s.heading, t: text.slice(0, 600) });
    }
  }
  await writeFile(path.join(dist, 'search.json'), JSON.stringify(index));

  // Landing page
  const homeTpl = await readFile(path.join(here, 'theme/home.html'), 'utf8');
  const install = highlighter.codeToHtml(
    'composer config repositories.elide vcs https://github.com/0x15f/elide\ncomposer require 0x15f/elide:dev-main\nvendor/bin/elide help',
    { lang: 'sh', themes: { light: 'github-light', dark: 'github-dark-dimmed' }, defaultColor: false },
  );
  const bootstrap = highlighter.codeToHtml(
    `$application = \\Elide\\Laravel\\Bootstrap::application(dirname(__DIR__));\n\nreturn $application::configure(basePath: dirname(__DIR__))\n    // Keep your existing builder configuration here.\n    ->create();`,
    { lang: 'php', themes: { light: 'github-light', dark: 'github-dark-dimmed' }, defaultColor: false },
  );
  const home =
    head({
      route: '',
      title: 'Elide · Ahead-of-time transpilation for Laravel',
      description:
        'Elide inspects a Laravel application and generates PHP for supported dependency injection, dispatch, validation and framework paths. Experimental and unreleased.',
    }) +
    '\n<body class="home">\n' +
    topbar('', '') +
    homeTpl
      .replaceAll('{{MARK}}', MARK)
      .replaceAll('{{INSTALL}}', install)
      .replaceAll('{{BOOTSTRAP}}', bootstrap)
      .replaceAll('{{REPO}}', REPO)
      .replace(/\{\{link:([^}]+)\}\}/g, (_, r) => rel('', r)) +
    foot('');
  await writeFile(path.join(dist, 'index.html'), home);

  // 404 page (GitHub Pages serves /404.html for unknown paths; use absolute-safe links via SITE_URL when set)
  const base404 = SITE_URL ? SITE_URL + '/' : './';
  await writeFile(
    path.join(dist, '404.html'),
    head({ route: '', title: 'Not found · Elide', description: 'Page not found.' }).replaceAll('href="brand/', `href="${base404}brand/`).replaceAll('href="assets/', `href="${base404}assets/`) +
      `<body class="home"><main class="notfound"><img class="mascot" src="${base404}brand/ellie.svg" alt="Ellie, the Elide mascot" width="180" height="207"><h1>Elided.</h1><p>This page isn't part of the build.</p><a class="btn primary" href="${base404}">Back to Elide</a></main></body></html>`,
  );
  await writeFile(path.join(dist, '.nojekyll'), '');
  console.log(`built ${PAGES.length + 1} pages -> ${path.relative(root, dist)}`);
}

await build();
highlighter.dispose();

if (process.argv.includes('--serve')) {
  const types = { '.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.json': 'application/json', '.svg': 'image/svg+xml', '.png': 'image/png', '.woff2': 'font/woff2' };
  createServer(async (req, res) => {
    let p = decodeURIComponent(new URL(req.url, 'http://x').pathname);
    let f = path.join(dist, p);
    if (p.endsWith('/')) f = path.join(f, 'index.html');
    try {
      const body = await readFile(f);
      res.writeHead(200, { 'content-type': types[path.extname(f)] || 'application/octet-stream' });
      res.end(body);
    } catch {
      res.writeHead(404, { 'content-type': 'text/html' });
      res.end(await readFile(path.join(dist, '404.html')));
    }
  }).listen(4173, () => console.log('serving http://localhost:4173'));
}
