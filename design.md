# Alumni Portal – UI Design Specification

## 1. Overview
This specification defines the user interface architecture, layout grid, typography scale, color tokens, and component library for the **Istanbul University Faculty of Economics — Management Information Systems (MIS) Alumni Portal**. It translates the visual language established in [`brand.md`](brand.md) (synthesizing the *Dimension* grid, *Oakâme* shape language, and *Amrit Palace* editorial typography with the Istanbul University palette) into concrete HTML/CSS patterns implemented in [`brand.css`](brand.css).

---

## 2. Layout & Grid (Reference: `aa.md` – *Dimension*)
- **Base spacing unit:** `4px` (`--spacing-unit: 4px`)
- **Spacing scale:** `4px`, `8px`, `12px`, `16px`, `20px`, `24px`, `28px`, `32px`, `40px`, `48px`, `56px`, `64px`, `80px`
- **Page container max-width:** `1200px` (`--page-max: 1200px`)
- **Section vertical gap:** `64px – 80px` separated by `1px` Walnut Ink hairline dividers
- **Primary grid:** 4-column CSS Grid (`.grid-4`, `.card-grid`) with `20px` gutters (`--gutter: 20px`) for high information density without visual clutter
- **Card padding:** `28px` (`--card-pad: 28px`)
- **Shape & elevation:**
  - Cards & containers: `0px` border-radius (`--radius-card: 0`), `1px` hairline border, **no drop shadows**
  - Form inputs & selects: `10px` border-radius (`--radius-ui: 10px`)
  - Buttons & navigation pills: `9999px` full-pill radius (`--radius-pill: 9999px`)

---

## 3. Color Tokens (Reference: `brand.md` §4)
| Token | Hex | Role |
|-------|-----|------|
| `--brand-deep-green` | `#00733E` | Primary brand accent (primary buttons, links, active highlights, hero surfaces) |
| `--brand-sun-gold` | `#FDD525` | Highlight accent (active nav pills, call-to-action bands, badges, focus rings) |
| `--brand-soft-cyan` | `#94C5C7` | Secondary accent surface, tags, and informational highlights |
| `--brand-dark-green` | `#00381E` | Deep tone surface (footers, dark hero bands, display headings) |
| `--brand-mid-green` | `#005C32` | Secondary green tint and borders |
| `--brand-olive-gray` | `#737632` | Muted labels, eyebrows, metadata, and secondary text |
| `--color-linen-canvas` | `#F6F1EB` | Default page background surface |
| `--color-walnut-ink` | `#403A34` | Primary body copy and structural hairline borders |

---

## 4. Typography Scale (Reference: `bb.md` & `cc.md`)
- **Display & Headings (`--font-display`):** `'BwGradual', 'Satoshi', system-ui, sans-serif`
- **UI & Body (`--font-ui`):** `'Satoshi', system-ui, sans-serif`

| Token / Class | Size | Line Height | Letter Spacing | Usage |
|---------------|------|-------------|----------------|-------|
| `.hero-title`, `.display` | `120px` | `0.90` | `-0.056em` | Hero display headlines (uppercase) |
| `--fs-h` | `65px` | `0.92` | `-0.040em` | Major editorial section headings |
| `.section-title`, `--fs-h-sm` | `50px` | `0.95` | `-0.040em` | Page headers and section dividers (uppercase) |
| `--fs-sub`, `.stat-card .value` | `42px` | `1.00` | `-0.040em` | Key metric counters and subheadings |
| `--fs-title` | `20px` | `1.25` | `-0.020em` | Card titles |
| `.lead` | `18px` | `1.50` | `0` | Hero and section lead paragraphs |
| `body` | `16px` | `1.50` | `0` | Default body copy and table cells |
| `.label`, `.eyebrow` | `12px` | `1.20` | `+0.083em` | Uppercase metadata labels, table headers, eyebrows |

---

## 5. Core Components

| Component | Markup | CSS Classes | States & Rules |
|-----------|--------|-------------|----------------|
| **Top Navigation Bar** | `<header class="top-nav"><div class="top-nav__inner">…</div></header>` | `.top-nav`, `.top-nav__inner`, `.brand` | Sticky full-bleed Linen Canvas bar, `6px` Deep Green top rule, `1px` Walnut Ink bottom hairline |
| **Pill Navigation Button** | `<a href="…" class="pill">…</a>` | `.top-nav nav a`, `.pill` | `1px` Walnut Ink border, `9999px` radius; hover inverts to Deep Green fill; `.active` uses Sun Gold fill |
| **Filled Action Button** | `<button class="btn-primary">…</button>` | `.btn-primary`, `.btn-gold`, `.btn-danger` | `9999px` pill radius, solid brand fill (`#00733E` or `#FDD525`), `brightness(0.9)` on hover |
| **Category / Directory Card** | `<article class="card">…</article>` or `<a class="tile">…</a>` | `.card`, `.tile`, `.tile-media`, `.tile-body` | 4-column grid, `0px` corner radius, `1px` hairline border, `28px` padding, `20px` grid gutter; border turns Deep Green on hover |
| **Hero Display Header** | `<section class="hero-banner"><h1 class="hero-title">…</h1></section>` | `.hero-title`, `.thumb-strip` | `120px` uppercase display type with optional 4-item thumbnail strip (`20px` gap, `1px` active border) |
| **Stats Strip** | `<section class="stats-grid"><div class="stat-card">…</div></section>` | `.stats-grid`, `.stat-card` | Shared `1px` hairline cell borders, `42px` display numbers, `12px` uppercase Olive Gray labels |
| **Data Table & Filter Bar** | `<div class="table-card"><table>…</table></div>` | `.table-card`, `.filter-bar`, `.filter-tabs`, `.tab-btn` | Sharp container (`0px` radius), uppercase `12px` headers, Linen Canvas row hover, pill status badges |
| **Modal Dialog** | `<div class="modal-overlay"><div class="modal-content">…</div></div>` | `.modal`, `.modal-overlay`, `.modal-content` | Dark green backdrop (`rgba(0, 56, 30, 0.72)`), Linen Canvas dialog with `6px` Sun Gold top border |

---

## 6. Responsive Breakpoints
| Breakpoint | Layout & Typography Adjustments |
|------------|----------------------------------|
| **`≥ 961px` (Desktop)** | Full 4-column grid (`.grid-4`), `120px` hero display title, horizontal pill navigation |
| **`601px – 960px` (Tablet)** | Grids collapse to 2 columns, hero display title scales to `60px`, section titles scale to `42px` |
| **`≤ 600px` (Mobile)** | Single-column stack (`1fr`), collapsible menu toggle (`.nav-toggle`), hero display title scales to `44px`, `20px` card padding |

---

## 7. Interaction & Accessibility Checklist
- **Pill button hover:** Background transitions to `--brand-deep-green` (`#00733E`) with `--color-linen-canvas` (`#F6F1EB`) text (`0.2s ease`).
- **Active navigation state:** Highlighted with `--brand-sun-gold` (`#FDD525`) background and `--brand-dark-green` (`#00381E`) bold text.
- **Focus visibility:** All interactive elements display a `2px solid var(--brand-sun-gold)` outline with `2px` offset on `:focus-visible`.
- **Contrast compliance:** Dark Green (`#00381E`) and Walnut Ink (`#403A34`) on Linen Canvas (`#F6F1EB`) and Sun Gold (`#FDD525`) exceed WCAG AA contrast ratios.
- **Semantic structure:** Landmarks (`<header>`, `<nav>`, `<main>`, `<section>`, `<footer>`), ARIA attributes on modals and mobile menu toggles, and keyboard-accessible controls across all views.
