// Loader tokens + the launcher tab and the teaser, from DSGN21000x's 1.0 "Soft" design (design/v2/final, [L] marks),
// in D33 Warm ink colours (design/widget-warm).
// Lives in the bubble because the launcher needs it before the panel loads.
// Changes from the reference CSS, on purpose:
// - px instead of rem everywhere: rem follows the theme's <html> font-size (62.5% themes would shrink the widget).
// - --flareo-brand / --flareo-on-brand resolve per scheme from --flareo-brand-dark|light (+ computed --flareo-on-brand-*), set
//   inline on the host from brand settings, so one host works in both schemes. The same for the owner's panel palette.
// - Logical properties: the tab docks to the inline end (the "Right" setting) or start ([data-side=left]), so it and
//   the panel mirror on right-to-left sites (ARCH, R3 decisions 5).
// - [data-float] (offset from the side > 0, set by color.ts): a full pill instead of the docked tab.
// - The pulse nudge and the arrival slide animate translate (compositor only). --flareo-out is +1 when the tab's screen
//   edge is on the right (right side, ltr) and -1 when it is on the left (left side, or right side on an rtl page).
// - The arrival slide runs when the tab first paints (not at the 1 s burst), so it never jumps out and back.
// - --flareo-lift (set by stacking.ts) raises the closed launcher above a cookie card.
// - --flareo-reserve-block (set from outside, on the host) keeps the launcher, teaser and panel above a fixed bar: the
//   admin's save bar under the live preview (D34). 0 on the site.
export const launcherCss = `
:host{--flareo-brand:var(--flareo-brand-light,#FFC531);--flareo-on-brand:var(--flareo-on-brand-light,#1E1C18);--flareo-brand-hover:var(--flareo-brand-hover-light,color-mix(in srgb,var(--flareo-brand) 90%,#1E1C18));--flareo-edge:#1E1C18;--flareo-surface-body:var(--flareo-surface-body-light,#F5F0E8);--flareo-surface:var(--flareo-surface-light,#FBF9F6);--flareo-ink:var(--flareo-ink-light,#1E1C18);--flareo-focus:var(--flareo-focus-light,#1E1C18);--flareo-dot:#B42318;--flareo-ring:#FFFFFF;--flareo-shadow:0 8px 20px rgb(30 28 24/.2);--flareo-font:system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue","Noto Sans",Arial,sans-serif;--flareo-font-mono:ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace;--flareo-launcher-offset-x:0px;--flareo-launcher-offset-y:28px;--flareo-z:2147483647;--flareo-fast:140ms;--flareo-base:220ms;--flareo-curve:cubic-bezier(.22,1,.36,1);color-scheme:light}
:host([data-scheme=dark]){--flareo-brand:var(--flareo-brand-dark,#FFC531);--flareo-on-brand:var(--flareo-on-brand-dark,#1E1C18);--flareo-brand-hover:var(--flareo-brand-hover-dark,color-mix(in srgb,var(--flareo-brand) 90%,#1E1C18));--flareo-surface-body:var(--flareo-surface-body-dark,#141311);--flareo-surface:var(--flareo-surface-dark,#1F1D1A);--flareo-ink:var(--flareo-ink-dark,#F4F1E8);--flareo-focus:var(--flareo-focus-dark,#F4F1E8);--flareo-shadow:0 8px 20px rgb(0 0 0/.45);color-scheme:dark}
@media (prefers-reduced-motion:reduce){:host{--flareo-fast:0ms;--flareo-base:0ms}}
@media (max-width:480px){:host{--flareo-launcher-offset-y:20px!important}}
*,*::before,*::after{box-sizing:border-box}
svg{display:block;flex:none}
.flareo-launcher{all:unset;box-sizing:border-box;z-index:var(--flareo-z);display:grid;place-items:center;padding-inline-start:4px;cursor:pointer;background:var(--flareo-brand);color:var(--flareo-on-brand);border:1.5px solid var(--flareo-edge);border-inline-end:0;border-start-start-radius:28px;border-end-start-radius:28px;border-start-end-radius:0;border-end-end-radius:0;box-shadow:var(--flareo-shadow);-webkit-tap-highlight-color:transparent}
.flareo-launcher,.flareo-probe{position:fixed;inset-inline-end:var(--flareo-launcher-offset-x);bottom:calc(var(--flareo-launcher-offset-y) + env(safe-area-inset-bottom) + var(--flareo-reserve-block,0px));width:62px;height:56px}
:host([data-side=left]) :is(.flareo-launcher,.flareo-probe){inset-inline:var(--flareo-launcher-offset-x) auto}
.flareo-probe{visibility:hidden;pointer-events:none}
:host([data-side=left]) .flareo-launcher{padding-inline:0 4px;border:1.5px solid var(--flareo-edge);border-inline-start:0;border-start-start-radius:0;border-end-start-radius:0;border-start-end-radius:28px;border-end-end-radius:28px}
:host([data-float]) .flareo-launcher{padding:0;border:1.5px solid var(--flareo-edge);border-radius:28px}
.flareo-launcher:hover{background:var(--flareo-brand-hover);width:68px}
.flareo-launcher:active{width:60px}
.flareo-launcher:focus-visible{outline:2px solid transparent;box-shadow:0 0 0 2px var(--flareo-ring),0 0 0 5px var(--flareo-edge),var(--flareo-shadow)}
.flareo-launcher svg{width:30px;height:30px;grid-area:1/1}
.i-chat{display:grid;place-items:center;grid-area:1/1;width:30px;height:30px;border-radius:9px;overflow:hidden}
.i-chat svg,.i-chat img{width:100%;height:100%;object-fit:cover}
.flareo-bot--face svg{--flareo-face-fill:var(--flareo-on-brand);color:var(--flareo-brand)}
.flareo-launcher .i-open,.flareo-launcher[aria-expanded=true] .i-chat,.flareo-launcher[aria-busy=true] :is(.i-chat,svg){display:none}
.flareo-launcher[aria-expanded=true] .i-open{display:block}
.flareo-spin{display:none;grid-area:1/1;width:22px;height:22px;border-radius:50%;border:2.5px solid currentColor;border-right-color:transparent;animation:flareo-spin .8s linear infinite}
.flareo-launcher[aria-busy=true] .flareo-spin{display:block}
.flareo-launcher[data-error]::after{content:"";position:absolute;top:-3px;inset-inline-start:-3px;width:14px;height:14px;border-radius:50%;background:var(--flareo-dot);box-shadow:0 0 0 2.5px var(--flareo-ring)}
:host([data-side=left]) .flareo-launcher[data-error]::after{inset-inline:auto -3px}
@media (max-width:639.98px){.flareo-launcher[aria-expanded=true]{display:none}}
:host(:not([data-open])) .flareo-launcher{bottom:calc(var(--flareo-launcher-offset-y) + env(safe-area-inset-bottom) + var(--flareo-reserve-block,0px) + var(--flareo-lift,0px))}
:host([data-covered]:not([data-open])) .flareo-launcher{visibility:hidden}
@media (prefers-reduced-motion:no-preference){.flareo-launcher{transition:background-color var(--flareo-fast) var(--flareo-curve),width var(--flareo-fast) var(--flareo-curve),bottom var(--flareo-base) var(--flareo-curve);animation:flareo-slide var(--flareo-base) var(--flareo-curve)}.flareo-launcher[data-pulse]{animation:flareo-slide var(--flareo-base) var(--flareo-curve),flareo-nudge .6s var(--flareo-curve) 2}}
.flareo-launcher{--flareo-out:1}:host([data-side=left]) .flareo-launcher,.flareo-launcher:dir(rtl){--flareo-out:-1}:host([data-side=left]) .flareo-launcher:dir(rtl){--flareo-out:1}
@keyframes flareo-nudge{50%{translate:calc(var(--flareo-out)*-8px)}}
@keyframes flareo-slide{from{translate:calc(var(--flareo-out)*100%)}}
@media (prefers-reduced-motion:reduce){.flareo-spin{animation-duration:2.4s}}
@media (forced-colors:active){.flareo-launcher{border:1px solid CanvasText}}
@keyframes flareo-spin{to{transform:rotate(360deg)}}
.flareo-launcher.flareo-retry{position:static;width:auto;height:auto;border:1.5px solid var(--flareo-edge);border-radius:12px;padding:12px 16px;font:400 14px/1.4 var(--flareo-font)}
.flareo-teaser{position:fixed;z-index:var(--flareo-z);inset-inline-end:calc(var(--flareo-launcher-offset-x) + 76px);bottom:calc(var(--flareo-launcher-offset-y) + env(safe-area-inset-bottom) + var(--flareo-reserve-block,0px) + var(--flareo-lift,0px) + 28px);translate:0 50%;max-width:min(240px,calc(100vw - var(--flareo-launcher-offset-x) - 92px));font:400 14.5px/1.45 var(--flareo-font);letter-spacing:normal;text-align:start;animation:flareo-tin var(--flareo-base) var(--flareo-curve);transition:bottom var(--flareo-base) var(--flareo-curve)}
.flareo-teaser[hidden],:host([data-open]) .flareo-teaser{display:none}
:host([data-side=left]) .flareo-teaser{inset-inline:calc(var(--flareo-launcher-offset-x) + 76px) auto}
.flareo-teaser__open{all:unset;box-sizing:border-box;display:block;cursor:pointer;padding:10px 14px;border-radius:18px;background:var(--flareo-surface);color:var(--flareo-ink);box-shadow:var(--flareo-shadow);overflow-wrap:anywhere}
.flareo-teaser__open:hover{text-decoration:underline;text-underline-offset:3px}
.flareo-teaser__open:focus-visible{outline:2px solid transparent;box-shadow:0 0 0 2px var(--flareo-ring),0 0 0 5px var(--flareo-edge)}
@keyframes flareo-tin{from{opacity:0;transform:translateY(6px)}}
@media (prefers-reduced-motion:reduce){@keyframes flareo-tin{from{opacity:0}}.flareo-teaser{transition:none}}
@media (forced-colors:active){.flareo-teaser__open{border:1px solid CanvasText}}
`;
