# Audit Images

Analyzes image display configuration: image field formatters, image styles,
responsive image styles and lazy loading.

## Why This Matters

Image fields that show the original upload, or one fixed size on every screen,
load far more data than needed on mobile. That hurts user experience and Core
Web Vitals.

## What It Checks

Four scored factors with equal weight (25% each):

- **Essential Modules**: Responsive Image missing gives 0 and raises
  `MISSING_ESSENTIAL_MODULE` (error). Recommended modules (ImageAPI Optimize,
  WebP) raise `MISSING_RECOMMENDED_MODULE` (notice) without affecting the
  score; the WebP notice is skipped when image styles already convert to a
  modern format.
- **Image Fields**: every image field formatter in every view mode.
  `IMAGE_WITHOUT_STYLE` (error, -20 points) for the original image shown
  at full size; `IMAGE_NOT_RESPONSIVE` (warning, -10 points) for a plain image
  style instead of a responsive one. A style that bounds the width to 220 px or
  less (avatars, thumbnails) is not flagged.
- **Unused Styles**: -5 points per image style or responsive image style that
  nothing uses (`UNUSED_IMAGE_STYLE`, `UNUSED_RESPONSIVE_STYLE`, notices).
  Styles that any configuration depends on count as used. A style shipped by
  an installed extension (`IMAGE_STYLE_PROVIDED_BY_EXTENSION`) or whose URLs
  appear in a text field (`IMAGE_STYLE_POSSIBLY_USED_IN_CONTENT`) is reported
  as information only.
- **Lazy Loading**: percentage of image fields with lazy loading; fields set
  explicitly to eager are left out.

Informational sections (not scored): Image Styles, Responsive Image Styles,
CKEditor Image Styles and Image Field Analysis.

## Configuration

- **Require responsive images** (`require_responsive_image`, default on):
  turn off for projects that deliberately use plain image styles. Plain
  styles are then not flagged, and a missing Responsive Image module is
  acknowledged instead of lowering the score. Fields with no style at all are
  still reported.

## Acknowledging Findings

With `require_responsive_image` off, the missing Responsive Image module is
kept in the report as an acknowledged finding that does not affect the score.

- Responsive Image, ImageAPI Optimize and WebP listed in `not_needed_modules`
  (main Audit settings) are acknowledged.

## Requirements

- Depends on `audit:audit`, `drupal:field` and `drupal:image`.
- Responsive Image is optional unless the setting above requires it.
