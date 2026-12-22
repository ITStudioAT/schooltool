<template>
    <div class="lichtglas">
        <img :src="lichtglasImage" class="lichtglas-art" width="960" height="700" alt="" />
        <div class="lichtglas-copy">
            <h1 id="school-entry-title" lang="en">stay.<span>tuned</span></h1>
            <p>Wir machen Schulprozesse schneller, einfacher und übersichtlicher.</p>
        </div>
        <slot />
    </div>
</template>

<script setup>
import lichtglasImage from '../../../../images/schooltool-lichtglas.svg'
</script>

<style scoped>
.lichtglas {
    --lichtglas-surface: #eaf5e8;
    --lichtglas-ink: #122f1d;
    --lichtglas-accent: #246340;
    position: relative;
    isolation: isolate;
    display: grid;
    align-content: center;
    justify-items: start;
    gap: clamp(16px, 2vw, 26px);
    min-height: clamp(320px, 34vw, 480px);
    overflow: hidden;
    padding: clamp(24px, 5vw, 64px);
    border: 1px solid #bfd2bd;
    border-radius: 12px;
    background: var(--lichtglas-surface);
    color: var(--lichtglas-ink);
}

.lichtglas::after {
    position: absolute;
    z-index: -1;
    inset: 0;
    background: linear-gradient(90deg, var(--lichtglas-surface) 24%, #eaf5e8e6 34%, #eaf5e86e 50%, transparent 65%);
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

.lichtglas h1 {
    margin: 0;
    font-family: Inter, system-ui, sans-serif;
    font-size: clamp(3rem, 7.25vw, 6.75rem);
    font-weight: 800;
    line-height: 0.98;
    letter-spacing: -0.075em;
}

.lichtglas h1 span {
    color: var(--lichtglas-accent);
}

.lichtglas p {
    max-width: 39ch;
    margin: clamp(12px, 1.8vw, 20px) 0 0;
    color: #3f5b48;
    font-size: clamp(1rem, 1.45vw, 1.14rem);
    line-height: 1.5;
}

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

    .lichtglas h1 {
        font-size: clamp(2.5rem, 11vw, 4.15rem);
    }
}

@media (prefers-reduced-motion: reduce) {
    .lichtglas-art {
        animation: none;
    }
}
</style>
