# Brand Guidelines

## Overview
This document consolidates the visual language for the brand, drawing from three style references you provided and the custom color palette.

---

## 1. Grid System (Reference: **aa.md** – *Dimension*)
- **Density:** comfortable, with a **base unit of 4 px**.
- **Spacing Scale:**
  - 4 px (`--spacing-4`)
  - 6 px (`--spacing-6`)
  - 8 px (`--spacing-8`)
  - 10 px (`--spacing-10`)
  - 12 px (`--spacing-12`)
  - 14 px (`--spacing-14`)
  - 16 px (`--spacing-16`)
  - 20 px (`--spacing-20`)
  - 22 px (`--spacing-22`)
  - 24 px (`--spacing-24`)
  - 28 px (`--spacing-28`)
  - 32 px (`--spacing-32`)
  - 40 px (`--spacing-40`)
  - 44 px (`--spacing-44`)
  - 48 px (`--spacing-48`)
  - 56 px (`--spacing-56`)
- **Layout:**
  - Page max‑width: **1200 px**
  - Section gap: **64‑80 px**
  - Card padding: **28 px**
  - Element gap: **8‑16 px**
- **Border Radius:**
  - UI elements: **10 px**
  - Cards: **24 px**
  - Buttons (pill): **9999 px** (full‑rounded)
- **Shadows:** subtle inset hairline (used only on dark surfaces).

---

## 2. General Shape & Component Language (Reference: **bb.md** – *Oakâme*)
- **Theme:** light, editorial‑gallery feel.
- **Base colors:**
  - **Linen Canvas** – `#f6f1eb` (page background)
  - **Walnut Ink** – `#403a34` (primary dark text & borders)
- **Typography:** Single typeface **BwGradual** (geometric sans). Scale jumps from tiny labels (10‑12 px) to monumental displays (120‑250 px); no intermediate sizes.
- **Components:**
  - **Top Navigation Bar:** full‑bleed, 60‑80 px high, hair‑line border, no background fill.
  - **Pill Navigation Button:** 1 px Walnut Ink border, fully rounded, hover inverts colors.
  - **Filled Action Button:** solid Walnut Ink background, square corners.
  - **Product Category Card:** 4‑column grid, 0 px radius, 1 px border, 20 px gutters, image‑bleed.
  - **Hero Thumbnail Strip:** horizontal row of 4 small thumbnails, 20 px gap, active thumbnail gets 1 px border.
  - **Hero Display Title:** massive BwGradual display text (120‑250 px) over a full‑bleed photograph.
  - **Section Heading:** uppercase, 50‑60 px, hairline divider separates sections.
- **Do’s:** use only the defined colors, maintain hairline borders, avoid shadows, keep the extreme type‑scale.
- **Don’t:** introduce new hues, gradients, or intermediate font sizes.

---

## 3. Typography & Font Details (Reference: **cc.md** – *Amrit Palace*)
- **Primary Display Typeface:** **TT Ramillas Variable** (serif, weight 300). Display sizes range from **22 px** up to **115 px**; all headings are **uppercase** with tight negative tracking.
- **Primary UI Typeface:** **Satoshi** (geometric sans, weight 500/700). Used for navigation, buttons, body copy, and the 199 px hero word‑mark.
- **Font Scale (selected tokens):**
  - Caption: 13 px
  - Body: 15 px (regular) – 16 px for larger body sections
  - Subheading: 42 px
  - Heading‑sm: 50 px
  - Heading: 65 px
  - Display: 115 px
- **Letter‑spacing:** gets tighter as size grows (e.g., –0.0400 em at 115 px, –0.0140 em at 42 px).
- **Line‑height:** compressed for large displays (≈0.8) and looser for body (≈1.4‑1.5).
- **Component Examples:**
  - Ghost Outlined Button (transparent, 1 px parchment border, radius 3 px)
  - Hero Word‑mark (199 px Satoshi, uppercase)
  - Editorial Section Heading (TT Ramillas, 65‑115 px)
- **Do’s & Don’ts** mirror the Oakâme rules: **no extra accent colors**, **no shadows**, **sharp card corners** (0 px) except for buttons.

---

## 4. Custom Color Palette (Your Provided Colors)
| Name | Hex | Suggested Use |
|------|-----|----------------|
| **Deep Green** | `#00733e` | Primary brand accent (e.g., buttons, links) |
| **Sun Gold** | `#fdd525` | Highlight elements, call‑to‑action emphasis |
| **Soft Cyan** | `#94C5C7` | Secondary background or subtle UI elements |
| **Very Dark Green** | `#00381E` | Dark text, footers, or deep‑tone surfaces |
| **Mid Green** | `#005C32` | Alternate UI tint, border colour |
| **Olive Gray** | `#737632` | Muted decorative accents, icon tints |

**Integration Guidance**
- Pair **Deep Green** (`#00733e`) with **Soft Cyan** (`#94C5C7`) for a fresh, modern feel while keeping the editorial vibe.
- Use **Sun Gold** sparingly as an accent (e.g., hover states, active tabs) to draw attention without breaking the restrained palette.
- For dark backgrounds or footers, combine **Very Dark Green** (`#00381E`) with **Mid Green** (`#005C32`) for tonal depth.
- **Olive Gray** works well for secondary text, icon strokes, or subtle borders.

---

## 5. Combined Visual System
1. **Base Surface** – Light canvas (`#f6f1eb` from Oakâme) or your own **Soft Cyan** (`#94C5C7`) if a cooler feel is desired.
2. **Typography** – Use **BwGradual** for the main brand language where a light theme is required (as in Oakâme). For the darker, more editorial vibe, switch to **TT Ramillas Variable** + **Satoshi** (Amrit Palace).
3. **Grid & Spacing** – Apply the 4 px base unit; keep 20 px gutters for grid cards (Dimension) and 8‑16 px gaps between UI elements.
4. **Buttons** – Primary actions can be solid **Deep Green** (`#00733e`) with white text, or the Oakâme **filled action button** style (Walnut Ink) if you prefer a monochrome look. Secondary actions use pill‑style outlines.
5. **Imagery** – Full‑bleed lifestyle or atmospheric photos, no overlays except subtle gradient washes (if you keep the Oakâme gradient concept).

---

## 6. Sample CSS Variables (Starter)
```css
:root {
  /* Brand Colors */
  --brand-deep-green: #00733e;
  --brand-sun-gold: #fdd525;
  --brand-soft-cyan: #94c5c7;
  --brand-dark-green: #00381e;
  --brand-mid-green: #005c32;
  --brand-olive-gray: #737632;
  /* Reference Colors */
  --color-linen-canvas: #f6f1eb;
  --color-walnut-ink: #403a34;
  /* Typography */
  --font-primary: 'BwGradual', system-ui, sans-serif;
  --font-display: 'TT Ramillas Variable', serif;
  --font-ui: 'Satoshi', system-ui, sans-serif;
  /* Spacing */
  --spacing-unit: 4px;
  --spacing-20: 20px;
  --spacing-40: 40px;
}
```

---

## 7. Implementation Checklist
- [ ] Apply the **grid** and **spacing** tokens across layout components.
- [ ] Use the **type scale** as defined (no intermediate sizes).
- [ ] Choose one of the two type families per page context (light vs. dark editorial).
- [ ] Integrate the **custom palette** while respecting the original do’s & don’ts.
- [ ] Verify that all components follow the **hairline‑border** and **no‑shadow** rules.
- [ ] Test UI contrast for accessibility (WCAG AA at minimum).

---

*This brand guide blends the three style references you provided with your bespoke color palette, creating a cohesive visual system that can be applied consistently across web, mobile, and print.*