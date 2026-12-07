// Panel CSS for the 1.0 "Soft" design (DSGN21000x, design/v2/final/widget-spec.md + reference/widget.css), on the
// existing class names. Tokens live in ./theme.ts and ../bubble-css.ts.
// Changed from the reference on purpose: px instead of rem (a theme's root font-size must not reach the widget);
// explicit resets on buttons/inputs (`all: unset` is not used on form controls, so focus rings and a11y stay native);
// logical properties, so the panel mirrors on right-to-left sites; the 640 px phone breakpoint stays as before;
// the home view's header keeps its name for screen readers (#flareo-title labels the dialog) and hides it visually.
export const panelCss = `
.flareo-sr,[data-view=home] .flareo-header__id{position:absolute!important;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}
button,input,textarea{font:inherit;color:inherit;margin:0;letter-spacing:inherit}
p,h2{margin:0}
.flareo-panel{position:fixed;z-index:var(--flareo-z);bottom:calc(var(--flareo-launcher-offset-y) + env(safe-area-inset-bottom) + var(--flareo-reserve-block,0px) + 68px);inset-inline-end:max(16px,var(--flareo-launcher-offset-x));width:400px;max-width:calc(100vw - 32px);height:min(640px,calc(100vh - 120px - var(--flareo-panel-reserve,0px) - var(--flareo-reserve-block,0px)));height:min(640px,calc(100dvh - 120px - var(--flareo-panel-reserve,0px) - var(--flareo-reserve-block,0px)));display:flex;flex-direction:column;overflow:hidden;background:var(--flareo-surface-body);color:var(--flareo-ink);border-radius:var(--flareo-radius-panel);box-shadow:var(--flareo-shadow-panel);font:400 var(--flareo-text-md)/var(--flareo-leading) var(--flareo-font);letter-spacing:normal;text-align:start;text-transform:none;-webkit-font-smoothing:antialiased;animation:flareo-in var(--flareo-base) var(--flareo-curve)}
:host([data-side=left]) .flareo-panel{inset-inline:max(16px,var(--flareo-launcher-offset-x)) auto}
.flareo-panel[hidden]{display:none}
@keyframes flareo-in{from{opacity:0;transform:translateY(12px)}}
@media (prefers-reduced-motion:reduce){.flareo-panel{animation:none}}
@media (max-width:639.98px){.flareo-panel,:host([data-side=left]) .flareo-panel{inset:0;width:100%;max-width:none;height:100%;height:100dvh;border-radius:0;box-shadow:none;padding-bottom:env(safe-area-inset-bottom)}}
/* A2 modes. Inline: in the page's flow at the block's height (never taller than the screen). Fullscreen: over the
   viewport, below the admin bar (WordPress sets --wp-admin--admin-bar--height on <html>; it reaches the shadow root). */
:host([data-mode=inline]) .flareo-panel{position:relative;inset:auto;z-index:auto;width:100%;max-width:none;height:min(var(--flareo-embed-h,600px),calc(100vh - 32px));height:min(var(--flareo-embed-h,600px),calc(100dvh - 32px));border:1px solid var(--flareo-border);border-radius:var(--flareo-radius-card);box-shadow:none;padding-bottom:0;animation:none}
:host([data-mode=fullscreen]) .flareo-panel{inset:var(--wp-admin--admin-bar--height,0px) 0 0;width:auto;max-width:none;height:auto;border-radius:0;box-shadow:none;animation:none;padding-bottom:env(safe-area-inset-bottom)}
:host([data-mode=fullscreen]) :is(.flareo-body,.flareo-footer){padding-inline:max(14px,calc((100% - 760px)/2))}
:host([data-mode=fullscreen]) .flareo-header__btn{width:40px;height:40px}

.flareo-header{position:relative;z-index:2;flex:none;display:flex;align-items:flex-start;justify-content:flex-end;gap:6px;padding:12px 12px 6px 16px}
[data-view=home] .flareo-header{position:absolute;inset:0 0 auto;padding:12px}
.flareo-header__id{flex:1 1 auto;min-width:0;display:flex;align-items:center;gap:10px;padding-top:4px}
.flareo-header__btn+.flareo-header__id{padding-inline-start:4px}
.flareo-header__logo{flex:none;width:30px;height:30px;border-radius:var(--flareo-radius-icon);object-fit:contain}
.flareo-header__text{min-width:0;display:flex;flex-direction:column}
.flareo-header__name{font:700 var(--flareo-text-md)/1.25 var(--flareo-font);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.flareo-header__status{display:flex;align-items:center;gap:6px;font-size:var(--flareo-text-sm);line-height:1.4;color:var(--flareo-ink-muted)}
.flareo-header__status::before{content:"";flex:none;width:7px;height:7px;border-radius:50%;background:var(--flareo-online)}
.flareo-header__btn{flex:none;width:36px;height:36px;display:grid;place-items:center;padding:0;border:0;border-radius:var(--flareo-radius-full);background:var(--flareo-surface);color:var(--flareo-ink);box-shadow:var(--flareo-shadow-float);cursor:pointer;transition:background-color var(--flareo-fast) var(--flareo-curve)}
.flareo-header__btn:hover{background:var(--flareo-surface-hover)}
.flareo-header__btn:focus-visible{outline:2px solid transparent;box-shadow:0 0 0 2px var(--flareo-surface),0 0 0 4px var(--flareo-focus)}
.flareo-header__btn:disabled{color:var(--flareo-ink-muted);box-shadow:none;opacity:.7;cursor:default;background:var(--flareo-surface)}
.flareo-header__btn svg{width:18px;height:18px}

.flareo-body{position:relative;flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;padding:10px 14px 14px;display:flex;flex-direction:column;gap:12px}
.flareo-body{-webkit-mask-image:linear-gradient(transparent,#000 10px);mask-image:linear-gradient(transparent,#000 10px)}
[data-view=home] .flareo-body{-webkit-mask-image:none;mask-image:none}
[data-view=home] .flareo-body{padding:0 0 14px;gap:8px}
.flareo-center{align-items:center;justify-content:center;text-align:center;gap:10px;padding:24px}
.flareo-log{display:flex;flex-direction:column;gap:12px;margin-top:auto}
.flareo-log:empty{display:none}

.flareo-greeting{display:flex;flex-direction:column;gap:6px;padding:60px 22px 22px;margin-bottom:6px;background:var(--flareo-deep);color:var(--flareo-on-deep)}
.flareo-greeting .flareo-bot-av{margin-bottom:8px;box-shadow:0 0 0 2px rgb(255 255 255/.14)}
.flareo-greeting__title{font:700 var(--flareo-text-xl)/1.2 var(--flareo-font);letter-spacing:-.015em;text-wrap:balance}
.flareo-greeting__intro{color:var(--flareo-ink-muted);text-wrap:pretty}
.flareo-greeting .flareo-greeting__intro{color:var(--flareo-on-deep-muted)}
.flareo-option{--flareo-row:var(--flareo-surface);display:flex;align-items:center;gap:12px;width:auto;margin-inline:14px;text-align:start;padding:14px;border:0;border-radius:var(--flareo-radius-tile);background:var(--flareo-row);color:var(--flareo-ink);box-shadow:var(--flareo-shadow-card);cursor:pointer;transition:background-color var(--flareo-fast) var(--flareo-curve)}
.flareo-option:hover{--flareo-row:var(--flareo-surface-hover)}
.flareo-option:focus-visible{outline:2px solid transparent;box-shadow:0 0 0 2px var(--flareo-surface-body),0 0 0 4px var(--flareo-focus)}
.flareo-option__icon{flex:none;width:36px;height:36px;display:grid;place-items:center;border-radius:var(--flareo-radius-icon);background:var(--flareo-chip)}
.flareo-option__icon svg,.flareo-option>svg:last-child{width:18px;height:18px}
.flareo-option>svg:last-child{color:var(--flareo-ink-muted)}
.flareo-option__text{flex:1 1 auto;min-width:0;display:flex;flex-direction:column}
.flareo-option__title{font-weight:700;line-height:1.35}
.flareo-option__desc{font-size:var(--flareo-text-sm);color:var(--flareo-ink-muted)}
.flareo-option__desc--clip{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.flareo-team{display:flex;align-items:center;flex:none;padding-inline-start:6px}
.flareo-team__a{position:relative;display:grid;place-items:center;width:26px;height:26px;flex:none;border-radius:9px;object-fit:cover;box-shadow:0 0 0 2px var(--flareo-row);background:var(--flareo-chip);font:700 11px/1 var(--flareo-font);color:var(--flareo-ink)}
.flareo-team__a+.flareo-team__a{margin-inline-start:-6px}
.flareo-team__more{z-index:0;font-size:10px;letter-spacing:-.02em;padding-inline-start:6px}

.flareo-bot-av{flex:none;display:grid;place-items:center;overflow:hidden;border-radius:var(--flareo-radius-icon);background:var(--flareo-deep);color:var(--flareo-mark)}
.flareo-bot-av svg{width:62%;height:62%}
.flareo-bot-av.flareo-bot--assistant svg{width:66%;height:66%}
.flareo-bot-av.flareo-bot--face svg{width:100%;height:100%;--flareo-face-fill:var(--flareo-deep);color:var(--flareo-mark)}
.flareo-bot-av img{width:100%;height:100%;object-fit:cover}
.flareo-msg__head .flareo-bot-av{border-radius:7px}

.flareo-msg{display:flex;flex-direction:column;gap:10px;max-width:100%}
.flareo-msg__body{overflow-wrap:anywhere}
.flareo-msg--visitor{align-self:flex-end;max-width:82%;gap:4px}
.flareo-msg--visitor .flareo-msg__body{padding:10px 14px;border-radius:var(--flareo-radius-pill);background:var(--flareo-chip);color:var(--flareo-ink);font-weight:500;white-space:pre-wrap}
.flareo-msg--ai{align-self:stretch;padding:14px 16px;border-radius:var(--flareo-radius-card);background:var(--flareo-surface);box-shadow:var(--flareo-shadow-card)}
.flareo-msg--agent{align-self:flex-start;max-width:85%;gap:6px;padding:12px 14px;border-radius:var(--flareo-radius-card);border-inline-start:4px solid var(--flareo-deep);background:var(--flareo-surface);box-shadow:var(--flareo-shadow-card)}
.flareo-msg__head{display:flex;align-items:center;gap:8px;font-size:var(--flareo-text-sm)}
.flareo-msg__label{font-size:var(--flareo-text-sm);font-weight:600;color:var(--flareo-ink-muted)}
.flareo-msg__head .flareo-msg__label{display:flex;align-items:center;gap:8px;min-width:0;font-weight:700;color:var(--flareo-ink)}
.flareo-ai{flex:none;padding:1px 7px;border-radius:var(--flareo-radius-full);background:var(--flareo-chip);color:var(--flareo-ink);font:700 10.5px/1.5 var(--flareo-font);letter-spacing:.02em}
.flareo-msg__status,.flareo-typing-row{display:flex;align-items:center;gap:6px;font-weight:600;color:var(--flareo-ink-muted)}
.flareo-msg__status{margin-inline-start:auto}
.flareo-msg__status::before,.flareo-typing i{content:"";flex:none;width:8px;height:8px;border-radius:50%;background:var(--flareo-brand);box-shadow:0 0 0 1.5px var(--flareo-edge)}
.flareo-typing-row{gap:8px;font-size:var(--flareo-text-sm);min-height:21px}
.flareo-typing{display:inline-flex}
.flareo-typing i{animation:flareo-dot 1s infinite alternate ease-in-out}
@keyframes flareo-dot{to{opacity:.35}}
@media (prefers-reduced-motion:reduce){.flareo-typing i{animation:none}}
.flareo-system{align-self:center;padding:2px 12px;font-size:var(--flareo-text-sm);color:var(--flareo-ink-muted);text-align:center}
.md{line-height:var(--flareo-leading)}
.md p,.md ul,.md ol,.md pre{margin:0 0 10px}
.md>:last-child{margin-bottom:0}
.md ul,.md ol{padding-inline-start:20px}
.md li+li{margin-top:6px}
.md code{font-family:var(--flareo-font-mono);font-size:13px;padding:1px 5px;border-radius:6px;background:var(--flareo-surface-sunken)}
.md pre{padding:8px 12px;border-radius:var(--flareo-radius-input);background:var(--flareo-surface-sunken);overflow-x:auto;white-space:pre}
.md pre code{padding:0;background:none}
.md a,.flareo-privacy a{color:var(--flareo-link);font-weight:600;text-decoration:underline 2px;text-underline-offset:3px;text-decoration-skip-ink:auto}
.md a:hover{text-decoration-thickness:3px}
.flareo-msg__meta{font-size:var(--flareo-text-xs);color:var(--flareo-ink-muted)}
.flareo-msg__meta--error{display:flex;align-items:center;gap:4px;align-self:flex-end;font-size:var(--flareo-text-sm);font-weight:600;color:var(--flareo-danger)}
.flareo-msg__meta--error svg{width:14px;height:14px}
.flareo-help{margin:0;font-size:var(--flareo-text-sm);color:var(--flareo-ink-muted)}.flareo-help .flareo-link-btn{color:var(--flareo-ink);font-weight:600}.flareo-help .flareo-link-btn:hover{text-decoration-thickness:3px}
.flareo-link-btn{min-height:24px;padding:0;border:0;background:none;color:inherit;font:inherit;text-decoration:underline 2px;text-underline-offset:3px;cursor:pointer}
.flareo-link-btn[disabled]{opacity:.5;cursor:not-allowed}

.flareo-sources{display:flex;flex-direction:column;gap:6px}
.flareo-sources__list{display:flex;flex-wrap:wrap;gap:8px;margin:0;padding:0;list-style:none}
.flareo-chip{display:inline-flex;align-items:center;gap:6px;max-width:100%;min-height:32px;padding:0 12px;border-radius:var(--flareo-radius-full);background:var(--flareo-chip);color:var(--flareo-ink);text-decoration:none;font-size:var(--flareo-text-sm);font-weight:600;line-height:1.2;transition:background-color var(--flareo-fast) var(--flareo-curve)}
.flareo-chip:hover{background:var(--flareo-surface-hover)}
.flareo-chip svg{width:15px;height:15px}
.flareo-chip__title{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:240px}
.flareo-cite{display:inline-grid;place-items:center;min-width:17px;height:17px;padding:0 4px;margin-inline-start:2px;border-radius:var(--flareo-radius-full);vertical-align:2px;background:var(--flareo-brand);color:var(--flareo-on-brand);box-shadow:0 0 0 1.5px var(--flareo-edge);font:700 10px/1 var(--flareo-font);text-decoration:none;white-space:nowrap}
.md a.flareo-cite{color:var(--flareo-on-brand);text-decoration:none}
a.flareo-cite:hover{background:var(--flareo-brand-hover)}
.flareo-sources__cards{display:flex;gap:8px;margin:0 -4px;padding:2px 4px 4px;list-style:none;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:thin}
.flareo-sources__cards>li{flex:0 0 calc(50% - 4px);min-width:0;display:flex;scroll-snap-align:start}
.flareo-src{flex:1;min-width:0;display:flex;flex-direction:column;gap:6px;padding:10px 10px 9px;border-radius:var(--flareo-radius-tile);background:var(--flareo-surface-sunken);color:var(--flareo-ink);text-decoration:none;transition:background-color var(--flareo-fast) var(--flareo-curve)}
a.flareo-src:hover{background:var(--flareo-surface-hover)}
.flareo-src__n{flex:none;width:22px;height:22px;display:grid;place-items:center;border-radius:7px;background:var(--flareo-deep);color:var(--flareo-on-deep);font:700 11px/1 var(--flareo-font)}
.flareo-src__tx{min-width:0;display:flex;flex-direction:column;gap:2px}
.flareo-src__t{font-size:var(--flareo-text-sm);font-weight:700;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.flareo-src__u{font-size:var(--flareo-text-xs);color:var(--flareo-ink-muted);line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.flareo-src--pending{justify-content:center;background:transparent;border:1.5px dashed var(--flareo-border-control);color:var(--flareo-ink-muted)}
.flareo-src--pending .flareo-src__n{display:none}
.flareo-src--pending .flareo-src__t{font-weight:500}

.flareo-stream__text{white-space:pre-wrap;overflow-wrap:anywhere;line-height:var(--flareo-leading)}
.flareo-stream .flareo-stream__text::after{content:"";display:inline-block;width:8px;height:16px;margin-inline-start:2px;vertical-align:-3px;border-radius:3px;background:var(--flareo-brand);box-shadow:0 0 0 1px var(--flareo-edge);animation:flareo-caret 1s steps(2) infinite}
@keyframes flareo-caret{to{visibility:hidden}}
@media (prefers-reduced-motion:reduce){.flareo-stream .flareo-stream__text::after{animation:none}}
.flareo-msg--partial .flareo-msg__body{color:var(--flareo-ink-muted)}
.flareo-msg--partial .flareo-msg__body::after{content:" …";color:var(--flareo-ink-muted)}
.flareo-msg--partial .flareo-msg__meta--error{align-self:flex-start}

.flareo-notice{display:grid;grid-template-columns:32px 1fr;column-gap:12px;row-gap:2px;padding:14px 16px;border-radius:var(--flareo-radius-card);background:var(--flareo-surface-sunken);color:var(--flareo-ink)}
.flareo-notice>svg{grid-row:1/span 3;width:32px;height:32px;padding:7px;border-radius:var(--flareo-radius-icon);background:var(--flareo-chip);color:var(--flareo-ink)}
.flareo-notice__title{font-weight:700}
.flareo-notice__text,.flareo-notice__actions{grid-column:2}
.flareo-notice__actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.flareo-notice--warning{background:var(--flareo-warning-bg)}
.flareo-notice--warning>svg{background:var(--flareo-warning);color:var(--flareo-warning-bg)}
.flareo-notice--warning .flareo-notice__title{color:var(--flareo-warning)}
.flareo-notice--danger{background:var(--flareo-danger-bg)}
.flareo-notice--danger>svg{background:var(--flareo-danger);color:var(--flareo-on-danger)}
.flareo-notice--danger .flareo-notice__title{color:var(--flareo-danger)}
.flareo-msg--ai .flareo-notice{margin:2px -4px -2px}

.flareo-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:38px;padding:0 16px;border:0;border-radius:var(--flareo-radius-tile);font:700 var(--flareo-text-sm)/1 var(--flareo-font);cursor:pointer;text-decoration:none;transition:background-color var(--flareo-fast) var(--flareo-curve)}
.flareo-btn svg{width:16px;height:16px}
.flareo-btn--primary{background:var(--flareo-brand);color:var(--flareo-on-brand);box-shadow:inset 0 0 0 1.5px var(--flareo-edge)}
.flareo-btn--primary:hover{background:var(--flareo-brand-hover)}
.flareo-btn--secondary{background:var(--flareo-chip);color:var(--flareo-ink)}
.flareo-btn--secondary:hover,.flareo-btn--ghost:hover{background:var(--flareo-surface-hover)}
.flareo-btn--ghost{background:transparent;color:var(--flareo-ink);padding:0 12px}
.flareo-btn--sm{min-height:32px;padding:0 12px}
.flareo-btn--block{width:100%}
.flareo-btn:is([disabled],[aria-disabled=true]){background:var(--flareo-surface-hover);color:var(--flareo-ink-muted);box-shadow:none;cursor:not-allowed}

:is(.flareo-btn,.flareo-chip,.flareo-cite,.flareo-src,.flareo-link-btn,.md a,.flareo-privacy a,.flareo-composer__send,.flareo-composer__mic):focus-visible{outline:2px solid var(--flareo-focus);outline-offset:2px}
:focus{outline:none}
[tabindex="-1"]:focus-visible{outline:none}

.flareo-form{display:flex;flex-direction:column;gap:12px;margin:0 var(--flareo-gutter);padding:16px;border-radius:var(--flareo-radius-card);background:var(--flareo-surface);box-shadow:var(--flareo-shadow-card)}
.flareo-body--home>.flareo-btn--block{width:auto;margin-inline:var(--flareo-gutter)}
.flareo-footer>.flareo-btn--block{width:auto;margin:0 calc(2*var(--flareo-gutter)) 8px}
:host([data-mode=fullscreen]) .flareo-footer>.flareo-btn--block{margin-inline:var(--flareo-gutter)}
.flareo-field{display:flex;flex-direction:column;gap:5px}
.flareo-label{font-size:var(--flareo-text-sm);font-weight:600}
.flareo-input{display:block;width:100%;min-height:42px;padding:10px 12px;font:400 var(--flareo-text-md)/1.4 var(--flareo-font);color:var(--flareo-ink);background:var(--flareo-surface);border:1px solid var(--flareo-border-control);border-radius:var(--flareo-radius-input)}
textarea.flareo-input{min-height:84px;resize:vertical;max-height:280px}
.flareo-input::placeholder,.flareo-composer__input::placeholder{color:var(--flareo-ink-muted);opacity:1}
.flareo-input:focus-visible{outline:0;border-color:var(--flareo-focus);box-shadow:0 0 0 1px var(--flareo-focus)}
.flareo-input[aria-invalid=true]{border-color:var(--flareo-danger);box-shadow:0 0 0 1px var(--flareo-danger)}
.flareo-input[readonly]{opacity:.7}
.flareo-hint{font-size:var(--flareo-text-sm);color:var(--flareo-ink-muted)}
.flareo-error{display:flex;align-items:center;gap:4px;font-size:var(--flareo-text-sm);font-weight:600;color:var(--flareo-danger)}
.flareo-error svg{width:14px;height:14px}
.flareo-hp{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
.flareo-challenge{min-height:66px}
.flareo-challenge__box{width:100%;min-height:66px;display:grid;place-items:center;border:1.5px dashed var(--flareo-border-control);border-radius:var(--flareo-radius-input)}
.flareo-gate{position:absolute;inset-inline:16px;bottom:96px;z-index:2;display:flex;flex-direction:column;gap:8px;padding:16px;background:var(--flareo-surface);color:var(--flareo-ink);border-radius:var(--flareo-radius-card);box-shadow:var(--flareo-shadow-panel)}

.flareo-footer{flex:none;display:flex;flex-direction:column}
.flareo-composer{display:flex;align-items:flex-end;gap:4px;min-height:56px;margin:0 10px 8px;padding:8px 8px 8px 16px;padding-inline:16px 8px;border-radius:var(--flareo-radius-card);background:var(--flareo-surface);box-shadow:var(--flareo-shadow-composer);transition:box-shadow var(--flareo-fast) var(--flareo-curve)}
.flareo-composer:focus-within{box-shadow:0 0 0 2px var(--flareo-focus),var(--flareo-shadow-composer)}
.flareo-composer__input{flex:1 1 auto;align-self:center;display:block;min-height:24px;max-height:120px;padding:0;resize:none;border:0;outline:0;background:transparent;font:400 var(--flareo-text-lg)/1.45 var(--flareo-font);color:var(--flareo-ink)}
.flareo-composer__send,.flareo-composer__mic{flex:none;display:grid;place-items:center;padding:0;border:0;cursor:pointer;transition:background-color var(--flareo-fast) var(--flareo-curve)}
.flareo-composer__send{width:40px;height:40px;border-radius:var(--flareo-radius-tile);background:var(--flareo-brand);color:var(--flareo-on-brand);box-shadow:inset 0 0 0 1.5px var(--flareo-edge)}
.flareo-composer__send:hover{background:var(--flareo-brand-hover)}
.flareo-composer__send svg,.flareo-composer__mic svg{width:19px;height:19px}
.flareo-composer__send:disabled{background:var(--flareo-surface-hover);color:var(--flareo-ink-muted);box-shadow:none;cursor:not-allowed}
.flareo-composer__mic{width:36px;height:36px;margin-block:2px;border-radius:var(--flareo-radius-full);background:transparent;color:var(--flareo-ink-muted)}
.flareo-composer__mic:hover{background:var(--flareo-surface-hover);color:var(--flareo-ink)}
.flareo-composer__mic[aria-pressed=true]{background:var(--flareo-danger-bg);color:var(--flareo-danger)}
.flareo-composer__mic:disabled{cursor:not-allowed;opacity:.6}
.flareo-composer--disabled{background:transparent;box-shadow:none;border:1.5px dashed var(--flareo-border-control)}
.flareo-composer--disabled .flareo-composer__input{cursor:not-allowed}
@media (max-width:639.98px){.flareo-composer__input,.flareo-input{font-size:16px}}
.flareo-voice-msg{margin:-2px 16px 8px;font-size:var(--flareo-text-sm);line-height:1.4;color:var(--flareo-ink-muted)}
.flareo-privacy{margin:0 16px 10px;font-size:var(--flareo-text-xs);line-height:1.5;color:var(--flareo-ink-muted);text-align:center;text-wrap:pretty}
.flareo-privacy a{color:inherit;font-weight:400;text-decoration-thickness:1px;text-underline-offset:2px}
.flareo-privacy .flareo-powered{font-weight:600}
.flareo-count{text-align:end;font-variant-numeric:tabular-nums}

.flareo-end{margin:auto 0;display:flex;flex-direction:column;align-items:center;text-align:center;gap:10px;padding:24px}
.flareo-end__icon{width:56px;height:56px;display:grid;place-items:center;border-radius:18px;background:var(--flareo-success-bg);color:var(--flareo-success)}
.flareo-end__icon svg{width:26px;height:26px}
.flareo-end__title{font:700 18px/1.4 var(--flareo-font)}
.flareo-end__text{color:var(--flareo-ink-muted);max-width:260px;text-wrap:pretty}
.flareo-end__text strong{color:var(--flareo-ink);font-weight:600;overflow-wrap:anywhere}
.flareo-end .flareo-btn{margin-top:6px}
.flareo-spinner{width:28px;height:28px;border-radius:50%;border:3px solid var(--flareo-chip);border-top-color:var(--flareo-ink);animation:flareo-spin .8s linear infinite}
@media (prefers-reduced-motion:reduce){.flareo-spinner{animation-duration:2.4s}}
@media (forced-colors:active){.flareo-panel,.flareo-chip,.flareo-cite,.flareo-src,.flareo-btn,.flareo-composer,.flareo-input,.flareo-option,.flareo-notice,.flareo-msg--ai,.flareo-msg--visitor .flareo-msg__body,.flareo-header__btn,.flareo-composer__send{border:1px solid CanvasText}.flareo-msg__status::before,.flareo-typing i{background:CanvasText}}
`;
