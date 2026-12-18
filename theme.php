<?php
// Shared look of the user and admin page, modelled on the Evolution skin.
?>
<style>
  /* Look of the Evolution skin. The --ui-* values are copied from the panel by
     the script below, so the page follows the colors of every installation. */
  /* The wrapper of the panel shrinks or grows with its content, which would
     widen the whole page as soon as a long text is opened. */
  #iframe-container { width: 100%; min-width: 0; }
  .sg-page { box-sizing: border-box; width: 100%; max-width: 980px; margin: 0 auto; padding: 16px; font-family: var(--sg-font, Montserrat, "Segoe UI", sans-serif); font-size: 12px; line-height: 1.67; color: #34383c; text-align: left;
    --sg-primary: rgb(var(--ui-primary-600, 37 99 235)); --sg-primary-hover: rgb(var(--ui-primary-700, 29 78 216)); --sg-line: #e5e7eb; --sg-zebra: #f9fafb; --sg-muted: #4b5563; --sg-bg: #fff; }
  .sg-page * { box-sizing: border-box; }
  .sg-page h2 { margin: 0 0 12px; padding-bottom: 8px; border-bottom: 1px solid var(--sg-line); font-size: 24px; font-weight: 500; line-height: 1.35; }
  .sg-page h3 { margin: 28px 0 4px; font-size: 16px; font-weight: 500; }
  .sg-page p { margin: 6px 0; }
  /* Running text is larger than table data, on the user and the admin page alike. */
  .sg-page p, .sg-page li { font-size: 14px; }
  .sg-page p code, .sg-page li code { font-size: 13px; }
  .sg-page .sg-hint p { font-size: inherit; }
  .sg-page.sg-admin { padding-bottom: 32px; }
  .sg-page .sg-toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; justify-content: space-between; margin: 16px 0 12px; }
  .sg-page label { display: block; margin-bottom: 4px; font-weight: 700; color: var(--sg-muted); }
  .sg-page select, .sg-page input { height: 36px; min-width: 360px; max-width: 100%; padding: 0 10px; border: 1px solid var(--sg-line); border-radius: 4px; background: var(--sg-bg); color: inherit; font: inherit; font-size: 14px; }
  .sg-page select:focus, .sg-page input:focus { outline: 2px solid var(--sg-primary); outline-offset: -1px; }
  .sg-page .sg-btn { display: inline-block; padding: 6px 14px; border: 1px solid var(--sg-primary); border-radius: 4px; background: var(--sg-primary); color: #fff; font: inherit; font-weight: 500; text-transform: uppercase; text-decoration: none; cursor: pointer; }
  .sg-page .sg-btn:hover { background: var(--sg-primary-hover); border-color: var(--sg-primary-hover); }
  .sg-page .sg-btn.sg-light { background: transparent; color: var(--sg-primary); text-transform: none; padding: 3px 12px; }
  .sg-page .sg-btn.sg-light:hover { background: var(--sg-primary); color: #fff; }
  .sg-page .sg-muted { color: var(--sg-muted); }
  /* Status pills: white symbol disc on a colored gradient */
  .sg-page .sg-badge { display: inline-flex; align-items: center; gap: 5px; padding: 1px 9px 1px 2px; font-size: 11px; line-height: 16px; border-radius: 999px; color: #fff; font-weight: 700; white-space: nowrap; box-shadow: 0 1px 2px rgba(0, 0, 0, .16); }
  .sg-page .sg-badge::before { content: ""; flex: none; width: 13px; height: 13px; border-radius: 50%; background: #fff center / 9px 9px no-repeat; }
  .sg-page .sg-ok { background: linear-gradient(180deg, #27b45a, #178a40); }
  .sg-page .sg-ok::before { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12'%3E%3Cpath d='M2 6.4l2.7 2.7L10 3.6' fill='none' stroke='%23178a40' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E"); }
  .sg-page .sg-fail { background: linear-gradient(180deg, #e0463b, #b3261e); }
  .sg-page .sg-fail::before { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12'%3E%3Cpath d='M3 3l6 6M9 3l-6 6' fill='none' stroke='%23b3261e' stroke-width='2.2' stroke-linecap='round'/%3E%3C/svg%3E"); }
  .sg-page .sg-warn { background: linear-gradient(180deg, #f0a421, #cf8200); }
  .sg-page .sg-warn::before { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12'%3E%3Cpath d='M6 2.4v4.4M6 9.4v.2' fill='none' stroke='%23cf8200' stroke-width='2.2' stroke-linecap='round'/%3E%3C/svg%3E"); }
  .sg-page .sg-none { background: linear-gradient(180deg, #9ca3af, #6b7280); }
  .sg-page td.sg-state { width: 1%; }
  /* Radicale status: badge on the left, what was checked on the right */
  .sg-page .sg-status { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 10px 14px; border: 1px solid var(--sg-line); border-radius: 4px; }
  .sg-page .sg-probe { display: inline-flex; align-items: stretch; border: 1px solid var(--sg-line); border-radius: 4px; overflow: hidden; white-space: nowrap; }
  .sg-page .sg-probe span { padding: 3px 10px; background: var(--sg-zebra); border-right: 1px solid var(--sg-line); color: var(--sg-muted); font-weight: 700; }
  .sg-page .sg-probe code { padding: 3px 10px; background: var(--sg-bg); }
  .sg-page a:not(.sg-btn) { color: var(--sg-primary); }
  .sg-page pre { padding: 10px 14px; border: 1px solid var(--sg-line); border-radius: 4px; background: var(--sg-zebra); overflow: auto; }
  .sg-page .sg-actions { display: flex; flex-wrap: wrap; gap: 5px; }
  .sg-page .sg-hint { margin-top: 12px; padding: 34px 20px; border: 1px dashed var(--sg-line); border-radius: 4px; background: var(--sg-zebra); text-align: center; font-size: 17px; font-weight: 500; line-height: 1.5; }
  .sg-page .sg-hint .sg-btn { margin-top: 10px; font-size: 13px; padding: 8px 20px; }
  /* display rules above would otherwise override the hidden attribute */
  .sg-page [hidden] { display: none !important; }
  .sg-page table { width: 100%; border-collapse: separate; border-spacing: 0; border: 1px solid var(--sg-line); border-radius: 4px; }
  .sg-page td { padding: 8px 14px; vertical-align: middle; border-top: 1px solid var(--sg-line); }
  .sg-page tr:first-child td { border-top: 0; }
  .sg-page tr:nth-child(even) td { background: var(--sg-zebra); }
  .sg-page td:first-child { width: 160px; font-weight: 700; color: var(--sg-muted); white-space: nowrap; }
  .sg-page .sg-copy { width: 1%; text-align: right; white-space: nowrap; }
  .sg-page code { font-family: Consolas, Menlo, monospace; font-size: 12px; wosg-break: break-all; }
  .sg-page details { margin: 8px 0; border: 1px solid var(--sg-line); border-radius: 4px; }
  .sg-page summary { padding: 9px 14px; cursor: pointer; font-weight: 700; color: var(--sg-muted); }
  .sg-page details[open] summary { border-bottom: 1px solid var(--sg-line); }
  .sg-page details > p, .sg-page details > ol { margin: 10px 14px; }
  .sg-page details > ol { padding-left: 18px; }
  :root[data-mode="dark"] body { background: #18181b; }
  :root[data-mode="dark"] .sg-page { color: #e4e4e7; --sg-line: #3f3f46; --sg-zebra: #27272a; --sg-muted: #a1a1aa; --sg-bg: #18181b; }
  @media (max-width: 640px) {
    .sg-page select, .sg-page input { min-width: 0; width: 100%; }
    .sg-page td { display: block; width: auto !important; text-align: left !important; border-top: 0; }
  }
</style>
<script>
  // The page runs in a frame of the panel (same origin): take over its theme.
  (function () {
    try {
      var panel = window.parent.document;
      if (panel === document) {
        return;
      }
      var from = panel.documentElement;
      var to   = document.documentElement;
      for (var i = 0; i < from.style.length; i++) {
        if (from.style[i].indexOf('--ui-') === 0) {
          to.style.setProperty(from.style[i], from.style.getPropertyValue(from.style[i]));
        }
      }
      if (from.getAttribute('data-mode')) {
        to.setAttribute('data-mode', from.getAttribute('data-mode'));
      }
      to.style.setProperty('--sg-font', window.parent.getComputedStyle(panel.body).fontFamily);
      var faces = document.createElement('style');
      Array.prototype.forEach.call(panel.styleSheets, function (sheet) {
        Array.prototype.forEach.call(sheet.cssRules, function (rule) {
          if (rule.type === CSSRule.FONT_FACE_RULE) {
            faces.textContent += rule.cssText;
          }
        });
      });
      document.head.appendChild(faces);
    } catch (e) {
      // No access to the panel: the fallback values above apply.
    }
  }());
</script>
