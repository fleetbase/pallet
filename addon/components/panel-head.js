import templateOnly from '@ember/component/template-only';

/**
 * `PanelHead` — the header of a Pallet record panel, laid out like the Fleet-Ops
 * detail sheet (B2): an optional media tile, the title with a muted meta line on
 * the first line, badges under it, and the panel's header actions as the row's
 * own last child, so the shared sheet header styles hold every action level with
 * the sheet's ↗ ▁ × on the top line however tall the heading grows.
 *
 * - `@title`
 * - `@header`: the panel header component's own args, forwarded to the actions
 * - blocks: `media`, `meta`, `badges`
 */
export default templateOnly();
