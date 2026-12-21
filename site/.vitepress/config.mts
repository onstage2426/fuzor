import { defineConfig } from 'vitepress'
import { readFileSync } from 'node:fs'
import { dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import llmstxt, { copyOrDownloadAsMarkdownButtons } from 'vitepress-plugin-llms'

// the Markdown lives in ../docs, outside this package: its compiled pages import Vue from here
const vueDir = dirname(fileURLToPath(import.meta.resolve('vue/package.json')))

const repo = 'https://github.com/onstage2426/fuzor'
const raw = 'https://raw.githubusercontent.com/onstage2426/fuzor/refs/heads'
const site = 'https://onstage2426.github.io/fuzor'
const branch = '2.x'

// Links that leave docs/ (the changelog, the upgrade guide, the design notes) point to GitHub,
// so the Markdown files keep the relative links that work on GitHub and in vendor/.
const outside: Record<string, string> = {
  '../CHANGELOG.md': `${repo}/blob/${branch}/CHANGELOG.md`,
  '../UPGRADE-2.0.md': `${repo}/blob/${branch}/UPGRADE-2.0.md`,
  'internals/decisions.md': `${repo}/blob/${branch}/docs/internals/decisions.md`,
}

// llms.txt lists the pages with the descriptions docs/README.md gives them: the docs index is the
// one place they are written. Bold lines become sections; links that leave docs/ go to the raw files.
function llmsToc(): string {
  const index = readFileSync(new URL('../../docs/README.md', import.meta.url), 'utf8')
  const out: string[] = []
  for (const line of index.replace(/\n {2,}/g, ' ').split('\n')) {
    const section = line.match(/^\*\*(.+)\*\*$/)
    if (section) {
      out.push('', `## ${section[1]}`, '')
      continue
    }
    if (!line.startsWith('- ')) {
      continue
    }
    // "- [A](a.md): what it covers", or a line of several links without a description
    const links = [...line.matchAll(/\[(.+?)\]\(([^)]+)\)/g)]
    const description = links.length === 1 ? line.slice(links[0].index + links[0][0].length) : ''
    for (const [, text, href] of links) {
      const url = outside[href] ? outside[href].replace(`${repo}/blob/`, `${raw}/`) : `${site}/${href}`
      out.push(`- [${text.replace(/^./, (c) => c.toUpperCase())}](${url})${description}`)
    }
  }
  return out.join('\n').trim()
}

export default defineConfig({
  title: 'Fuzor',
  description: 'Full-text search for PHP in one SQLite file: typo tolerance, filters, facets, sorting.',
  base: '/fuzor/',
  srcDir: '../docs',
  srcExclude: ['internals/**'],
  rewrites: { 'README.md': 'index.md' },
  cleanUrls: true,
  lastUpdated: true,
  head: [
    ['link', { rel: 'icon', type: 'image/svg+xml', href: '/fuzor/fuzor-favicon.svg' }],
    ['link', { rel: 'icon', href: '/fuzor/favicon.ico', sizes: '16x16 32x32 48x48' }],
  ],
  markdown: {
    theme: { light: 'github-light', dark: 'github-dark' },
    config(md) {
      md.use(copyOrDownloadAsMarkdownButtons, { showDownload: false })
      const render = md.renderer.rules.link_open ?? ((t, i, o, _e, s) => s.renderToken(t, i, o))
      md.renderer.rules.link_open = (tokens, idx, options, env, self) => {
        const href = tokens[idx].attrGet('href') ?? ''
        const [path, hash] = href.split('#')
        if (outside[path]) {
          tokens[idx].attrSet('href', outside[path] + (hash ? `#${hash}` : ''))
        }
        return render(tokens, idx, options, env, self)
      }
    },
  },
  vite: {
    // logo and favicons stay with the site, not in docs/
    publicDir: fileURLToPath(new URL('../public', import.meta.url)),
    plugins: [
      llmstxt({
        ignoreFiles: ['internals/**'],
        domain: 'https://onstage2426.github.io',
        toc: llmsToc(),
        customLLMsTxtTemplate: '# {title}\n\n{description}\n\n{toc}\n',
      }),
    ],
    resolve: { alias: [{ find: /^vue(?=\/|$)/, replacement: vueDir }] },
  },
  themeConfig: {
    logo: { light: '/fuzor-lockup-light.svg', dark: '/fuzor-lockup-dark.svg', alt: 'Fuzor' },
    siteTitle: false,
    nav: [
      { text: 'Guide', link: '/getting-started' },
      { text: 'Reference', link: '/reference' },
      { text: 'Changelog', link: `${repo}/blob/${branch}/CHANGELOG.md` },
    ],
    sidebar: [
      { text: 'Start here', items: [
        { text: 'Getting started', link: '/getting-started' },
        { text: 'Concepts', link: '/concepts' },
      ] },
      { text: 'Guides', items: [
        { text: 'Searching', link: '/searching' },
        { text: 'Filtering and facets', link: '/filtering-and-facets' },
        { text: 'Sorting', link: '/sorting' },
        { text: 'Formatting', link: '/formatting' },
        { text: 'Language', link: '/language' },
        { text: 'Indexing', link: '/indexing' },
        { text: 'Operations', link: '/operations' },
        { text: 'Performance', link: '/performance' },
        { text: 'Debugging', link: '/debugging' },
      ] },
      { text: 'Reference', items: [
        { text: 'API reference', link: '/reference' },
        { text: 'Upgrading from 1.x', link: `${repo}/blob/${branch}/UPGRADE-2.0.md` },
        { text: 'Changelog', link: `${repo}/blob/${branch}/CHANGELOG.md` },
      ] },
    ],
    outline: { level: [2, 3] },
    search: { provider: 'local' },
    socialLinks: [{ icon: 'github', link: repo }],
    editLink: { pattern: `${repo}/edit/${branch}/docs/:path`, text: 'Edit this page on GitHub' },
    footer: { message: 'Released under the MIT License.' },
  },
})
