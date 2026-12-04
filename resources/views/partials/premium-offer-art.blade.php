{{-- Raw inline SVG, by owner exception 2026-12-04 (docs/ai/ui-rules.md bars it elsewhere):
     the layers animate independently and take their colours from the modal's theme tokens,
     which neither an icon component nor a raster can do. Decorative only. --}}
<svg viewBox="0 0 600 600" class="h-40 w-auto sm:h-auto sm:w-full sm:max-w-[20rem]" role="presentation" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="po-box" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="var(--po-violet)" />
            <stop offset="1" stop-color="var(--po-violet-deep)" />
        </linearGradient>
        <linearGradient id="po-box-inner" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="var(--po-violet-deep)" />
            <stop offset="1" stop-color="var(--po-violet)" />
        </linearGradient>
        <linearGradient id="po-ribbon" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0" stop-color="var(--po-gold)" />
            <stop offset="1" stop-color="var(--po-gold-edge)" />
        </linearGradient>
        <linearGradient id="po-voucher" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="var(--po-lavender)" />
            <stop offset="1" stop-color="var(--po-violet)" />
        </linearGradient>
    </defs>

    <ellipse id="po-contact-shadow" class="po-layer" cx="300" cy="512" rx="150" ry="26" fill="var(--po-violet-deep)" opacity="0.18" />

    <g id="po-box-back" class="po-layer">
        <path d="M168 322h264v26l-18 14H186l-18-14z" fill="url(#po-box-inner)" />
    </g>

    <g id="po-voucher-back" class="po-layer">
        <rect x="312" y="196" width="128" height="176" rx="14" fill="url(#po-voucher)" />
        <rect x="328" y="222" width="96" height="7" rx="3.5" fill="#fff" opacity="0.72" />
        <text x="376" y="320" text-anchor="middle" font-size="74" font-weight="700" fill="var(--po-gold)" font-family="system-ui, sans-serif">%</text>
    </g>

    <g id="po-voucher-front" class="po-layer">
        <rect x="186" y="214" width="132" height="182" rx="14" fill="url(#po-voucher)" />
        <rect x="202" y="242" width="100" height="7" rx="3.5" fill="#fff" opacity="0.72" />
        <text x="252" y="344" text-anchor="middle" font-size="78" font-weight="700" fill="var(--po-gold)" font-family="system-ui, sans-serif">%</text>
    </g>

    <g id="po-box-front" class="po-layer">
        <path d="M168 348h264v110a26 26 0 0 1-26 26H194a26 26 0 0 1-26-26z" fill="url(#po-box)" />
        <rect x="276" y="348" width="48" height="136" fill="url(#po-ribbon)" />
    </g>

    <g id="po-lid" class="po-layer">
        <rect x="150" y="128" width="300" height="74" rx="26" fill="url(#po-box)" />
        <rect x="150" y="152" width="300" height="26" fill="url(#po-ribbon)" />
        <path d="M300 128c-26-44-96-52-96-10 0 24 44 28 96 10z" fill="url(#po-ribbon)" />
        <path d="M300 128c26-44 96-52 96-10 0 24-44 28-96 10z" fill="url(#po-ribbon)" />
        <circle cx="300" cy="126" r="19" fill="var(--po-gold)" />
    </g>

    <g fill="var(--po-gold)">
        <path class="po-star po-layer" d="M478 236l9 22 22 9-22 9-9 22-9-22-22-9 22-9z" />
        <path class="po-star po-layer" d="M126 262l8 19 19 8-19 8-8 19-8-19-19-8 19-8z" />
        <path class="po-star po-layer" d="M466 374l6 15 15 6-15 6-6 15-6-15-15-6 15-6z" />
        <path class="po-star po-layer" d="M142 404l6 14 14 6-14 6-6 14-6-14-14-6 14-6z" />
    </g>
</svg>
