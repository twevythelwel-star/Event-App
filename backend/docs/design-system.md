# EventBite Premium Design System

## Overview

EventBite's design system combines **modern luxury**, **minimalist enterprise software**, **editorial event discovery**, and **high-quality food photography** to create a premium, cohesive user experience across all platforms.

---

## Brand Identity

### Logo & Branding
- **Primary Logo:** EVENTBITE wordmark with electric lime accent
- **Favicon:** Square mark with lime "E" on dark background
- **Usage:** Consistent across all surfaces (web, mobile, email, print)

### Brand Personality
- **Sophisticated** - Premium but approachable
- **Editorial** - Magazine-quality event discovery
- **Operational** - Enterprise-grade host tools
- **Warm** - Food photography and community focus

---

## Color System

### Primary Palette

#### Dark Mode (Default)
```css
--color-background: #07111F;           /* Abyssal canvas */
--color-background-secondary: #0B192B; /* Secondary surface */
--color-surface: #10243A;              /* Standard cards */
--color-surface-elevated: #152C45;     /* Hover/modals */
--color-surface-floating: #1B3756;     /* Popovers */

--color-accent: #C7FF45;               /* Electric lime */
--color-accent-hover: #D7FF77;
--color-accent-text: #14210A;          /* Text on accent */

--color-purple: #8B5CF6;               /* Secondary accent */
--color-purple-text: #C4B5FD;
```

#### Light Mode
```css
--color-background: #F8FAFC;           /* Light canvas */
--color-background-secondary: #F1F5F9; /* Secondary surface */
--color-surface: #FFFFFF;              /* Standard cards */
--color-surface-elevated: #F8FAFC;     /* Hover/modals */
--color-surface-floating: #FFFFFF;     /* Popovers */

--color-accent: #C7FF45;               /* Electric lime (same) */
--color-accent-hover: #B2EE2B;
--color-accent-text: #14210A;
```

### Semantic Colors

```css
--color-success: #22C55E;
--color-warning: #F59E0B;
--color-error: #EF4444;
--color-info: #38BDF8;
```

### Text Colors

```css
--color-text-primary: #F8FAFC;         /* AAA contrast */
--color-text-secondary: #A8B6C8;       /* AA contrast */
--color-text-muted: #93A5BA;           /* AA contrast */
```

---

## Typography

### Font Families

```css
--font-display: "Plus Jakarta Sans", "Inter", sans-serif;
--font-sans: "Inter", -apple-system, sans-serif;
--font-mono: "JetBrains Mono", monospace;
```

### Type Scale

| Token | Size | Usage |
|-------|------|-------|
| `--text-display-size` | 30-44px | Hero headlines |
| `--text-page-size` | 24-32px | Page titles |
| `--text-section-size` | 19-23px | Section headers |
| `--text-card-size` | 17px | Card titles |
| `--text-body-size` | 15px | Body text |
| `--text-supporting-size` | 13.5px | Supporting text |
| `--text-label-size` | 13px | Labels |
| `--text-button-size` | 14px | Button text |
| `--text-price-size` | 18px | Prices |
| `--text-metric-size` | 26-34px | Dashboard metrics |
| `--text-status-size` | 12px | Status badges |

### Font Weights

- **Display:** 700 (Bold)
- **Headings:** 600 (Semibold)
- **Body:** 400 (Regular)
- **Labels:** 500 (Medium)
- **Buttons:** 600 (Semibold)

---

## Spacing Scale

### Base Grid (4px)

```css
--space-1: 0.25rem;   /* 4px */
--space-2: 0.5rem;    /* 8px */
--space-3: 0.75rem;   /* 12px */
--space-4: 1rem;      /* 16px */
--space-5: 1.25rem;   /* 20px */
--space-6: 1.5rem;    /* 24px */
--space-8: 2rem;      /* 32px */
--space-10: 2.5rem;   /* 40px */
--space-12: 3rem;     /* 48px */
```

### Layout Spacing

```css
--layout-page-padding-x: clamp(1rem, 3vw, 2rem);
--layout-page-padding-y: clamp(1.25rem, 2.5vw, 2rem);
--layout-section-gap: clamp(1.5rem, 3vw, 2.5rem);
--layout-card-padding: 1.25rem;
--layout-card-padding-lg: 1.5rem;
--layout-form-gap: 1.125rem;
--layout-grid-gap: 1.25rem;
```

---

## Border Radius

```css
--radius-xs: 6px;      /* Small elements */
--radius-sm: 8px;      /* Buttons, inputs */
--radius-md: 12px;     /* Cards, modals */
--radius-lg: 16px;     /* Large cards */
--radius-xl: 22px;     /* Hero elements */
--radius-pill: 9999px; /* Pills, badges */
```

---

## Shadows (3D Soft Realism)

### Elevation System

```css
/* Inset shadows for depth */
--shadow-3d-inset:
  inset 0 2px 5px rgba(2, 6, 14, 0.65),
  inset 0 1px 2px rgba(2, 6, 14, 0.45),
  0 1px 0 rgba(255, 255, 255, 0.05);

/* Subtle card shadow */
--shadow-subtle:
  inset 0 1px 0 rgba(255, 255, 255, 0.07),
  inset 0 -1px 0 rgba(0, 0, 0, 0.35),
  0 6px 18px -4px rgba(2, 6, 14, 0.52),
  0 2px 6px -1px rgba(2, 6, 14, 0.38);

/* Standard card shadow */
--shadow-card:
  inset 0 1px 0 rgba(255, 255, 255, 0.09),
  inset 0 -1px 0 rgba(0, 0, 0, 0.4),
  0 12px 30px -6px rgba(2, 6, 14, 0.65),
  0 4px 10px -2px rgba(2, 6, 14, 0.48);

/* Elevated shadow (modals, popovers) */
--shadow-elevated:
  inset 0 1px 0 rgba(255, 255, 255, 0.13),
  inset 0 -1px 0 rgba(0, 0, 0, 0.45),
  0 20px 44px -10px rgba(2, 6, 14, 0.76),
  0 8px 18px -4px rgba(2, 6, 14, 0.55);

/* Modal shadow */
--shadow-modal:
  inset 0 1px 0 rgba(255, 255, 255, 0.15),
  0 28px 64px -12px rgba(2, 6, 14, 0.88),
  0 10px 24px -6px rgba(2, 6, 14, 0.65);
```

### Button Shadows

```css
--shadow-btn-primary:
  inset 0 1.5px 0 rgba(255, 255, 255, 0.58),
  inset 0 -2px 0 rgba(20, 33, 10, 0.28),
  0 6px 18px -3px rgba(199, 255, 69, 0.28),
  0 2px 5px rgba(2, 6, 14, 0.45);

--shadow-btn-secondary:
  inset 0 1px 0 rgba(255, 255, 255, 0.1),
  inset 0 -2px 0 rgba(0, 0, 0, 0.42),
  0 4px 12px -2px rgba(2, 6, 14, 0.48);
```

---

## Motion & Animation

### Timing Functions

```css
--ease-out-quart: cubic-bezier(0.25, 1, 0.5, 1);
--ease-standard: cubic-bezier(0.4, 0, 0.2, 1);
```

### Durations

```css
--duration-fast: 140ms;    /* Micro-interactions */
--duration-normal: 200ms;  /* Standard transitions */
--duration-slow: 280ms;    /* Complex animations */
```

### Animation Standards

- **Hover states:** 140ms ease-out
- **Focus states:** 200ms ease-standard
- **Page transitions:** 280ms ease-out-quart
- **Loading states:** Continuous pulse
- **Success states:** 200ms scale + fade

---

## Iconography

### Icon System

- **Library:** Custom SVG icon system
- **Sizes:** 16px (sm), 20px (md), 24px (lg)
- **Stroke:** 2px consistent
- **Style:** Outlined, geometric

### Icon Usage

- **Navigation:** Arrow icons, menu icons
- **Actions:** Plus, minus, edit, delete
- **Status:** Check, alert, info, warning
- **Content:** Calendar, location, clock, users

---

## Component Library

### Buttons

#### Variants
- **Primary:** Electric lime background, dark text
- **Secondary:** Surface background, light text
- **Outline:** Border only, transparent background
- **Ghost:** No background, hover state only
- **Destructive:** Red background, white text
- **Icon:** Square, icon-only

#### Sizes
- **Small:** 32px height, 12px font
- **Medium:** 40px height, 14px font (default)
- **Large:** 48px height, 16px font

#### States
- **Default:** Standard appearance
- **Hover:** Slightly elevated, color shift
- **Active:** Pressed state, reduced shadow
- **Disabled:** 50% opacity, no pointer events
- **Loading:** Spinner, disabled state

### Forms

#### Input Types
- **Text:** Standard text input
- **Email:** Email validation
- **Password:** Masked input
- **Number:** Numeric input with steppers
- **Select:** Dropdown selection
- **Textarea:** Multi-line text
- **Checkbox:** Boolean selection
- **Radio:** Single selection from group
- **Toggle:** Switch control
- **File:** File upload
- **Search:** Search with icon

#### States
- **Default:** Standard appearance
- **Focus:** Accent border, focus ring
- **Error:** Red border, error message
- **Disabled:** 50% opacity, no pointer events
- **Required:** Asterisk indicator

### Cards

#### Variants
- **Panel:** Standard content card
- **Event:** Event-specific card with image
- **Food:** Food item card
- **Ticket:** Ticket card with QR
- **Order:** Order summary card
- **Payment:** Payment method card
- **Metric:** Dashboard metric card

#### Structure
- **Header:** Title, subtitle, actions
- **Body:** Main content
- **Footer:** Actions, metadata

### Navigation

#### Components
- **Header:** Top navigation bar
- **Sidebar:** Left navigation panel
- **Bottom Nav:** Mobile bottom navigation
- **Breadcrumbs:** Page hierarchy
- **Tabs:** Section navigation
- **Pagination:** Page navigation

### Feedback

#### Components
- **Alert:** Inline message (success, warning, error, info)
- **Toast:** Temporary notification
- **Modal:** Overlay dialog
- **Confirmation Dialog:** Action confirmation
- **Loading:** Loading spinner/skeleton
- **Empty State:** No content message
- **Error State:** Error message with recovery

### Data Display

#### Components
- **Data Table:** Tabular data with sorting/filtering
- **Metric Card:** Dashboard metric display
- **Chart:** Data visualization
- **Status Badge:** Status indicator
- **Progress Bar:** Progress indicator
- **Avatar:** User profile image

---

## Layout Patterns

### Page Structure

```
┌─────────────────────────────────────┐
│ Header (64px)                       │
├─────────────────────────────────────┤
│ Breadcrumbs                         │
├─────────────────────────────────────┤
│ Page Title + Actions                │
├─────────────────────────────────────┤
│ Content Area                        │
│ ┌─────────┬─────────────────────┐  │
│ │ Sidebar │ Main Content        │  │
│ │ (264px) │                     │  │
│ └─────────┴─────────────────────┘  │
└─────────────────────────────────────┘
```

### Grid System

- **Desktop:** 12-column grid, 24px gap
- **Tablet:** 8-column grid, 20px gap
- **Mobile:** 4-column grid, 16px gap

### Responsive Breakpoints

```css
--breakpoint-sm: 640px;   /* Small phones */
--breakpoint-md: 768px;   /* Tablets */
--breakpoint-lg: 1024px;  /* Desktops */
--breakpoint-xl: 1280px;  /* Large desktops */
```

---

## Accessibility

### WCAG 2.1 AA Compliance

- **Color Contrast:** 4.5:1 minimum for text
- **Focus Indicators:** Visible focus rings
- **Keyboard Navigation:** Full keyboard support
- **Screen Readers:** ARIA labels and roles
- **Touch Targets:** 44px minimum size

### Accessibility Features

- **Skip Links:** Skip to main content
- **Focus Trap:** Modal focus management
- **Live Regions:** Dynamic content announcements
- **Reduced Motion:** Respect user preferences
- **High Contrast:** Support for high contrast mode

---

## Implementation Guidelines

### CSS Architecture

```
public/css/
├── 01-tokens.css          # Design tokens
├── 02-typography-layout.css # Typography & layout
├── 03-buttons-forms.css   # Buttons & forms
├── 04-surfaces-cards.css  # Cards & surfaces
├── 05-navigation-motion.css # Navigation & animation
├── 06-components.css      # Shared components
├── 07-page-specific.css   # Page-specific styles
├── 08-button-variants.css # Button variants
├── 09-icon-system.css     # Icon system
├── 10-responsive.css      # Responsive utilities
└── 11-mobile-enhancements.css # Mobile-specific
```

### Blade Components

```
resources/views/components/
├── button.blade.php
├── card.blade.php
├── form-field.blade.php
├── data-table.blade.php
├── modal.blade.php
├── alert.blade.php
├── badge.blade.php
├── icon.blade.php
├── loading.blade.php
├── empty-state.blade.php
└── ... (40+ components)
```

### Usage Examples

#### Button
```blade
<x-button variant="primary" size="md" icon="plus">
    Create Event
</x-button>
```

#### Card
```blade
<x-card title="Event Details" subtitle="Manage your event">
    <p>Card content here</p>
</x-card>
```

#### Form Field
```blade
<x-form-field
    name="email"
    label="Email Address"
    type="email"
    required
    placeholder="you@example.com"
/>
```

#### Data Table
```blade
<x-data-table :columns="['Name', 'Email', 'Role']" :empty="$users->isEmpty()">
    @foreach($users as $user)
        <tr>
            <td>{{ $user->name }}</td>
            <td>{{ $user->email }}</td>
            <td>{{ $user->role }}</td>
        </tr>
    @endforeach
</x-data-table>
```

---

## Design Principles

### 1. Consistency
- Use design tokens for all values
- Follow established patterns
- Maintain visual hierarchy

### 2. Accessibility
- WCAG 2.1 AA compliance
- Keyboard navigation
- Screen reader support

### 3. Performance
- Minimal CSS/JS
- Efficient animations
- Optimized images

### 4. Maintainability
- Modular CSS architecture
- Reusable components
- Clear documentation

### 5. Premium Feel
- Subtle shadows and gradients
- Refined typography
- Smooth micro-interactions
- High-quality imagery

---

## Migration Guide

### From Legacy to New System

1. **Replace hardcoded colors** with CSS variables
2. **Use design tokens** for spacing, typography, shadows
3. **Adopt Blade components** for common UI patterns
4. **Remove inline styles** and move to CSS classes
5. **Standardize class names** to `eb-*` prefix

### Common Replacements

| Legacy | New |
|--------|-----|
| `style="color: #fff"` | `class="eb-text-primary"` |
| `class="btn btn-primary"` | `<x-button variant="primary">` |
| `class="card"` | `<x-card>` |
| `style="margin: 16px"` | `class="eb-mt-4"` |

---

## Support & Resources

### Documentation
- Design tokens: `public/css/01-tokens.css`
- Component examples: `resources/views/components/`
- Style guide: This document

### Tools
- **Design Tokens:** CSS custom properties
- **Component Library:** Laravel Blade components
- **Icon System:** Custom SVG icons
- **Build Process:** Vite for asset compilation

### Contact
For design system questions or contributions, contact the development team.
