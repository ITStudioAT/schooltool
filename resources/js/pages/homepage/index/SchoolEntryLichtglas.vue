<template>
    <div class="lichtglas" :class="[`lichtglas--${layout}`, { 'lichtglas--with-panel': $slots.panel }]">
        <img v-if="layout === 'lichtglas'" :src="lichtglasImage" class="lichtglas-art" width="960" height="700" alt="" />
        <div v-else-if="layout !== 'focus'" class="lichtglas-variant-art" aria-hidden="true">
            <LoginLayoutArtwork v-if="layout === '2027' || layout === '2028'" :layout="layout" />
        </div>
        <div class="lichtglas-lead">
            <div class="lichtglas-copy">
                <slot name="copy">
                    <h1 id="school-entry-title" lang="en">stay.<span>tuned</span></h1>
                </slot>
            </div>
            <slot />
        </div>
        <div v-if="$slots.panel" class="lichtglas-panel"><slot name="panel" /></div>
    </div>
</template>

<script setup>
import lichtglasImage from '../../../../images/schooltool-lichtglas.svg'
import LoginLayoutArtwork from '@/pages/components/LoginLayoutArtwork.vue'

defineProps({
    layout: { type: String, default: 'lichtglas' },
})
</script>

<style scoped>
.lichtglas {
    --lichtglas-surface: #eaf5e8;
    --lichtglas-ink: #122f1d;
    --lichtglas-accent: #246340;
    --lichtglas-muted: #3f5b48;
    --lichtglas-line: #bfd2bd;
    position: relative;
    isolation: isolate;
    display: grid;
    align-content: center;
    justify-items: start;
    gap: clamp(16px, 2vw, 26px);
    min-height: clamp(320px, 34vw, 480px);
    overflow: hidden;
    padding: clamp(24px, 5vw, 64px);
    border: 1px solid var(--lichtglas-line);
    border-radius: 12px;
    background: var(--lichtglas-surface);
    color: var(--lichtglas-ink);
}

.lichtglas::after {
    position: absolute;
    z-index: -1;
    inset: 0;
    background: linear-gradient(90deg, var(--lichtglas-surface) 24%,
        color-mix(in srgb, var(--lichtglas-surface) 90%, transparent) 34%,
        color-mix(in srgb, var(--lichtglas-surface) 43%, transparent) 50%, transparent 65%);
    content: '';
    pointer-events: none;
}

.lichtglas-art {
    position: absolute;
    z-index: -2;
    inset-block: 0;
    inset-inline-end: 0;
    width: 75%;
    height: 100%;
    object-fit: cover;
    object-position: center right;
    pointer-events: none;
    animation: lichtglas-settle 1600ms cubic-bezier(0.16, 1, 0.3, 1) both;
}

.lichtglas-copy :deep(h1) {
    margin: 0;
    font-family: Inter, system-ui, sans-serif;
    font-size: clamp(3rem, 7.25vw, 6.75rem);
    font-weight: 800;
    line-height: 0.98;
    letter-spacing: -0.075em;
}

.lichtglas-copy :deep(h1 span) {
    color: var(--lichtglas-accent);
}

.lichtglas-copy :deep(p) {
    max-width: 39ch;
    margin: clamp(12px, 1.8vw, 20px) 0 0;
    color: var(--lichtglas-muted);
    font-size: clamp(1rem, 1.45vw, 1.14rem);
    line-height: 1.5;
}

.lichtglas--original {
    --lichtglas-surface: #142a3a;
    --lichtglas-ink: #f0faf8;
    --lichtglas-accent: #ffad68;
    --lichtglas-muted: #d3e7ed;
    --lichtglas-line: #3b5f6b;
}

.lichtglas--focus {
    --lichtglas-surface: #0e1e35;
    --lichtglas-ink: #f3f8ff;
    --lichtglas-accent: #b7d4f8;
    --lichtglas-muted: #c1d5ec;
    --lichtglas-line: #344967;
    justify-items: center;
    min-height: clamp(240px, 29vw, 330px);
    text-align: center;
    background:
        radial-gradient(ellipse at 50% 30%, #254a78 0%, transparent 72%),
        var(--lichtglas-surface);
}

.lichtglas--focus::after { display: none; }

.lichtglas--focus .lichtglas-copy :deep(p) { margin-inline: auto; }

.lichtglas--2027 {
    --lichtglas-surface: #171613;
    --lichtglas-ink: #f3eddf;
    --lichtglas-accent: #ff885b;
    --lichtglas-muted: #e5ddcb;
    --lichtglas-line: #534a3f;
}

.lichtglas--2028 {
    --lichtglas-surface: #e6f4ec;
    --lichtglas-ink: #153d34;
    --lichtglas-accent: #24614f;
    --lichtglas-muted: #355a4d;
    --lichtglas-line: #a4c6b7;
}

.lichtglas-variant-art {
    position: absolute;
    z-index: -2;
    inset: 0 0 0 25%;
    overflow: hidden;
    pointer-events: none;
}

.lichtglas-variant-art :deep(svg) { display: block; width: 100%; height: 100%; }

.lichtglas--original .lichtglas-variant-art {
    display: grid;
    place-items: center;
    background: radial-gradient(ellipse at 65% 50%, #376d74 0%, #142a3a 75%);
}

.lichtglas--original .lichtglas-variant-art::before {
    position: absolute;
    inset: 0;
    background-image:
        linear-gradient(90deg, #ddfff51c 1px, transparent 1px),
        linear-gradient(#ddfff51c 1px, transparent 1px);
    background-size: 40px 40px;
    mask-image: radial-gradient(ellipse at 65% 50%, #000, transparent 78%);
    content: '';
}

.lichtglas--original .lichtglas-variant-art::after {
    width: clamp(80px, 18vw, 210px);
    aspect-ratio: 1;
    border: 1px solid #7eb4b6;
    border-radius: 17%;
    background:
        linear-gradient(140deg, #ffae5d, #ef651f) center / 43% 43% no-repeat,
        linear-gradient(148deg, #3a5f62, #112c35);
    box-shadow: 22px 26px 52px #0a162b99, -32px 28px 0 #91c8db2e, 40px -24px 0 #80c4b62e;
    transform: translateX(22%) rotate(-16deg) skewY(4deg);
    content: '';
}

.lichtglas-lead { display: contents; }

.lichtglas--with-panel {
    grid-template-columns: minmax(0, 1fr) minmax(0, .87fr);
    align-items: center;
    gap: clamp(18px, 4vw, 56px);
    padding: clamp(20px, 4.5vw, 58px);
}

.lichtglas--with-panel .lichtglas-lead {
    display: grid;
    min-width: 0;
    justify-items: start;
    gap: clamp(12px, 2vw, 22px);
    text-align: start;
}

.lichtglas--with-panel .lichtglas-copy :deep(h1) {
    font-size: clamp(2.6rem, 6.5vw, 5.8rem);
    overflow-wrap: anywhere;
}

.lichtglas--with-panel.lichtglas--focus .lichtglas-copy :deep(p) { margin-inline: 0; }
.lichtglas-panel { width: 100%; min-width: 0; }

@keyframes lichtglas-settle {
    from {
        opacity: 0.8;
        transform: translateY(7px) scale(1.015);
    }

    to {
        opacity: 1;
        transform: none;
    }
}

@media (max-width: 660px) {
    .lichtglas {
        min-height: 0;
        padding: 172px clamp(16px, 4vw, 26px) 24px;
    }

    .lichtglas::after {
        background: linear-gradient(0deg, var(--lichtglas-surface) calc(100% - 205px), transparent calc(100% - 105px));
    }

    .lichtglas-art {
        width: 100%;
        height: 205px;
        object-position: center 52%;
    }

    .lichtglas-variant-art { inset: 0 0 auto; height: 205px; }

    .lichtglas--focus { min-height: 0; padding-block: 36px; }

    .lichtglas-copy :deep(h1) {
        font-size: clamp(2.5rem, 11vw, 4.15rem);
    }
}

@media (max-width: 750px) {
    .lichtglas--with-panel {
        grid-template-columns: minmax(0, 1fr);
        min-height: 0;
        padding: clamp(13px, 4vw, 28px);
    }

    .lichtglas--with-panel::after {
        background:
            linear-gradient(90deg, var(--lichtglas-surface), transparent 85%) top / 100% 220px no-repeat,
            linear-gradient(transparent, var(--lichtglas-surface)) top / 100% 220px no-repeat;
    }

    .lichtglas--with-panel .lichtglas-art,
    .lichtglas--with-panel .lichtglas-variant-art { width: 100%; height: 220px; }
    .lichtglas--with-panel .lichtglas-variant-art { inset: 0 0 auto; }
    .lichtglas--with-panel .lichtglas-copy :deep(h1) { font-size: clamp(2.4rem, 10.5vw, 4.1rem); }
}

@media (prefers-reduced-motion: reduce) {
    .lichtglas-art {
        animation: none;
    }
}
</style>
