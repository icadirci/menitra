# Blog

Requested 2026-12-08: a marketing blog that brings in customers through search, with posts written in `/admin`, SEO fields per language and calls to action (CTAs) that can be placed **inside** the text and **around** it (left, right, end, mobile bar) to start a registration or send readers to the products.

Platform content (not tenant-owned), like FAQ and testimonials. Central domain only.

## Data model

| Table | Purpose |
|---|---|
| `blog_categories` + `blog_category_translations` | `is_active`, `sort_order`; per locale `slug` (unique per locale), `name`, `description`, `meta_title`, `meta_description` |
| `blog_ctas` + `blog_cta_translations` | Reusable CTA library: internal `name`, `style` (`BlogCtaStyle`: banner, card, inline, button), `target` (`BlogCtaTarget`), `custom_url` (only for `custom`: `https://…` or a site path, checked in the form and in `BlogCta::saving`), optional `image_path` (card), `is_active`, `public_id` (ULID, used in click links); per locale `eyebrow`, `heading`, `body`, `button_label` |
| `blog_posts` + `blog_post_translations` | `status` (`BlogPostStatus`: draft, published) + `published_at` (future = scheduled), category, `author_name`, cover (`platform/blog/`), `is_featured`, `show_toc`, CTA slots `left_cta_id` / `right_cta_id` / `end_cta_id` (null on CTA delete), `mobile_bar`; per locale `slug` (unique per locale), `title`, `excerpt`, `body` (jsonb block list), `cover_alt`, `meta_title`, `meta_description`, `canonical_url`, `noindex` |
| `blog_cta_clicks` | Daily counter per CTA × post × placement (`BlogCtaPlacement`), one atomic upsert per click. No visitor data |

`body` is jsonb (an exception to "jsonb only for unstructured data"): an ordered list of heterogeneous blocks. It is written only by `BlogPostService` after `BlogBody::normalise()`.

### Body blocks (`BlogBody`)

| Type | Data | Rendering |
|---|---|---|
| `text` | `markdown` | Markdown, raw HTML stripped, unsafe links dropped, external links `noopener noreferrer` + new tab; `#` becomes h2 (the title is the only h1); h2/h3 get ids and form the table of contents |
| `cta` | `cta_id`, `style` (optional override) | `x-blog.cta`, placement `inline` |
| `image` | `path` (`platform/blog/` only), `alt`, `caption`, `wide`, `width`/`height` (read by the service, no layout shift) | `<figure>` |
| `callout` | `tone` (tip, info, warning), `title`, `markdown` | note box, headings flattened |
| `quote` | `text`, `cite` | pull quote |
| `faq` | `items[{question, answer}]` (≤ 20) | accordion + `FAQPage` structured data |

Unknown types and fields, unknown CTA ids, images outside `platform/blog/` and empty blocks are dropped; strings are trimmed and capped.

## Language versions

A post or category exists in a language only when it has a translation there: no fallback on public pages (one URL per language; no duplicate content). The default locale (`tr`) is required, other locales are optional and removed when emptied. hreflang lists only existing versions; the language switcher sends readers of a missing language to that language's blog index.

## Public pages (`BlogController`)

| Route | Path |
|---|---|
| `marketing.{locale}.blog` (in `MarketingUrl::PAGES`) | `/blog`, `/en/blog` (`?page=`) |
| `marketing.{locale}.blog.category` | `/blog/kategori/{slug}`, `/en/blog/category/{slug}` |
| `marketing.{locale}.blog.post` | `/blog/{slug}`, `/en/blog/{slug}` |
| `blog.cta` | `/blog/go/{cta}?p={post}&at={placement}&l={locale}` (`throttle:blog-cta`, 30/min/IP) |
| `blog.preview` | `/blog/preview/{post}/{locale}` (`signed`, 24 h links from `/admin`) |

- Live = `published` and `published_at <= now()`; drafts, scheduled posts, inactive categories, missing translations and pages past the last one answer 404.
- **Post layout**: xl `[toc + left CTA] [article 720px] [right CTA, sticky]`; lg `[article] [right CTA]` with the toc collapsed above the text; below lg a single column where side CTAs follow the text and the **mobile bar** (right CTA, else end CTA) slides in after a quarter of the article, hides near the end CTA and can be dismissed for the session. Reading progress bar, active toc entry (`resources/js/lib/blog.js`, `Alpine.data('blogArticle')`), share links, related posts (same category first). Without JS everything except the bar and progress still works.
- **List layout**: category filter, the first post of the unfiltered first page as a large card, grid, a trial band (register + pricing) after the second row, numbered pagination with `rel=prev/next`.
- Article text is styled by `.blog-prose` in `app.css` (no typography plugin).

## SEO

`layouts/marketing` accepts an optional `$seo` (`App\Support\PageSeo`): canonical (or the translation's `canonical_url`), hreflang of existing versions + `x-default`, `noindex` (empty lists, `noindex` versions, previews), Open Graph `article` with cover image and times, `rel=prev/next`, JSON-LD `BlogPosting`, `BreadcrumbList` and `FAQPage` (encoded with `JSON_HEX_TAG` etc., so text can't close the script). `sitemap.xml` adds live posts (only indexable versions without a foreign canonical, with `lastmod`) and categories with live posts. Fixed pages work as before.

## CTA click tracking

CTA links point to `blog.cta`, never straight to the target: the controller looks up the active CTA by `public_id`, computes the destination from the stored target in the requested locale (`BlogCtaTarget::url()` or `custom_url`; the query never chooses it — no open redirect), counts the click only for a live post, a known placement and a non-bot user agent, and answers 302 with `X-Robots-Tag: noindex` and `no-store`. Unknown or inactive CTAs redirect to the blog index. Links carry `rel="nofollow"`. Previews link directly and count nothing. `/admin` shows clicks of the last 30 days per post and per CTA.

## `/admin` (group "Blog")

- **Posts** (`BlogPostResource`): language tabs with title (slug derived on blur), slug, excerpt, block builder, collapsible SEO section; side column with publishing (status, date, category, author, featured, cover 16:9) and CTA placement (right, left, end, mobile bar, toc). A new post starts with the slot CTAs of the last post. Preview / open buttons per language. Saved only by `BlogPostService` (validation, slug uniqueness, CTA/category existence, image ownership, image sizes, deletion of unreferenced images after commit).
- **Categories** (`BlogCategoryResource`, `BlogCategoryService`), **CTA library** (`BlogCtaResource`).
- Authorization: `BlogPostPolicy`, `BlogCategoryPolicy`, `BlogCtaPolicy` — any platform role, like the other marketing content.
- Images: `PlatformMedia` with `BLOG_DIRECTORY = platform/blog` (shop images stay restricted to `platform/shop`).

## Local sample content

`BlogDemoSeeder` (called by `DatabaseSeeder` outside production): three CTAs, two categories, three posts covering every block and placement.

## Tests

`tests/Feature/Marketing/BlogPageTest.php`, `tests/Feature/Admin/BlogAdminTest.php`, `tests/Unit/Services/BlogBodyTest.php`.

## Not built (possible next steps)

Tags, RSS feed, related-post selection by hand, CTA impressions (click-through rate), A/B variants of a CTA, attributing registrations to a post, scheduled-publish notifications.
