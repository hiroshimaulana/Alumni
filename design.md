# Alumni Portal – UI Design Specification

## 1. Overview
Brief description of the portal and its primary audience.

## 2. Layout & Grid
- Base unit: `4 px` (from brand.md)  
- Page max‑width: `1200 px`  
- Section gap: `64‑80 px`  
- 4‑column grid for the alumni directory cards (gutter = 20 px).

## 3. Color usage (refer to brand.md)
- **Primary accent**: `--brand-deep-green` (`#00733e`) → buttons, links.  
- **Highlight**: `--brand-sun-gold` (`#fdd525`) → hover states, call‑to‑action badges.  
- **Background**: `--color-linen-canvas` (`#f6f1eb`).

## 4. Typography (refer to brand.md)
- **Display headings** – `BwGradual` 120‑250 px, `letter‑spacing: -0.056em`.  
- **Body text** – `BwGradual` 18‑20 px, `line‑height: 1.4`.  
- **UI labels** – `Satoshi` 12‑14 px, uppercase, `letter‑spacing: +0.083em`.

## 5. Components
| Component | Markup (HTML) | CSS classes | States |
|-----------|---------------|------------|--------|
| Top navigation bar | `<nav class="top-nav">…</nav>` | `.top-nav` | default, sticky |
| Pill button | `<button class="pill">…</button>` | `.pill` | default, hover (inverse fill) |
| Filled action button | `<button class="btn-primary">…</button>` | `.btn-primary` | default, disabled |
| Category card | `<div class="card">…</div>` | `.card` | default, hover (border‑color) |
| Hero title | `<h1 class="hero-title">…</h1>` | `.hero-title` | static (no interactive states) |

*Add a short code snippet for each component if you like.*

## 6. Responsive behavior
| Breakpoint | Layout changes |
|-----------|----------------|
| **≤ 600 px** | Single‑column layout, nav collapses to hamburger, cards stack vertically. |
| **601 – 960 px** | Two‑column grid for cards, hero title scales to `60 px`. |
| **≥ 961 px** | Full 4‑column grid, hero title at `120 px`. |

## 7. Interaction notes
- **Hover on pill buttons** → background becomes `--brand-deep-green`, text becomes `--color-linen-canvas`.  
- **Filled button hover** → slight darkening (`filter: brightness(0.9)`).  
- **Links** – underline appears on hover, transition `0.2s`.

## 8. Asset list
- `logo.svg` – placed in `assets/` and referenced as `<img src="assets/logo.svg" alt="Brand logo">`.  
- Icon set (SVG) – `assets/icons/*.svg`.

## 9. Accessibility checklist
- Contrast ≥ AA for text vs. background.  
- All interactive elements reachable via keyboard (`tabindex`).  
- ARIA labels for navigation and hero sections.

---

### What to do next
1. **Create the file** (if you’re ready):
   ```powershell
   New-Item -Path "C:\Users\user\Alumni\design.md" -ItemType File -Force
   ```
2. Paste the template above (or a trimmed version) and start filling in the project‑specific details.
3. Commit when you’re satisfied:
   ```powershell
   cd C:\Users\user\Alumni
   git add design.md
   git commit -m "Add UI design specification"
   ```

Let me know if you’d like any sections expanded or if you need the file opened for you to edit!