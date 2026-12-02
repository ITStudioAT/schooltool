<template>
    <a ref="teaser" class="inselpost-teaser" :class="{ 'inselpost-teaser--animate': animate }" href="/spiele/inselpost">
        <span class="teaser-art" aria-hidden="true">
            <span class="teaser-islet teaser-islet--big"></span>
            <span class="teaser-islet teaser-islet--small"></span>
            <IslandTile class="teaser-tree" type="orchard" />
            <IslandTile class="teaser-house" type="house" />
            <IslandTile class="teaser-lighthouse" type="lighthouse" />
            <span class="teaser-ferry"><span></span></span>
        </span>
        <span class="teaser-content">
            <strong>Inselpost</strong>
            <span>Setze das erste Haus auf deiner Insel.</span>
        </span>
        <span class="teaser-action">Spielen <span aria-hidden="true">→</span></span>
    </a>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from 'vue'
import IslandTile from '../inselpost/IslandTile.vue'

const teaser = ref(null)
const animate = ref(false)
const minimumVisibleRatio = 0.35
let observer

onMounted(() => {
    if (!window.IntersectionObserver) {
        animate.value = true
        return
    }

    observer = new IntersectionObserver(([entry]) => {
        if (entry.intersectionRatio < minimumVisibleRatio) return

        animate.value = true
        observer.disconnect()
    }, { threshold: minimumVisibleRatio })
    observer.observe(teaser.value)
})

onUnmounted(() => observer?.disconnect())
</script>

<style scoped>
.inselpost-teaser {
    position: relative;
    z-index: 1;
    display: grid;
    grid-template-columns: 9.5rem minmax(0, 1fr) auto;
    align-items: center;
    gap: clamp(.65rem, 2.5vw, 1.5rem);
    width: min(100%, 43rem);
    min-height: 5.875rem;
    margin: 1.4rem 0 0;
    border: 1px solid #34717a;
    border-radius: 1rem;
    overflow: hidden;
    background: #073a48;
    color: #fff4d2;
    text-align: left;
    text-decoration: none;
    box-shadow: 0 .4rem 1rem #072b4438;
    transition: background-color .18s, border-color .18s;
}
.inselpost-teaser:hover { background-color: #104956; border-color: #80b7ad; }
.inselpost-teaser:focus-visible { outline: 3px solid #d48733; outline-offset: 4px; }
.teaser-art {
    position: relative;
    height: 100%;
    min-height: 5.875rem;
    overflow: hidden;
    background:
        radial-gradient(ellipse at 29% 56%, #4f9e98 0 35%, transparent 66%),
        repeating-linear-gradient(167deg, #286e7b 0 7px, #2c7582 7px 8px, #286e7b 8px 13px);
}
.teaser-islet {
    position: absolute;
    background: #77aa6d;
    box-shadow: inset 0 -7px #457a59, 0 3px #dfc58e, 0 7px #20546054;
    transform: rotate(-13deg);
}
.teaser-islet--big { inset: 23% 28% 22% 0; border-radius: 66% 33% 59% 31%; }
.teaser-islet--small { inset: 29% 2% 38% 76%; border-radius: 47% 47% 54% 57%; }
.teaser-tree, .teaser-house, .teaser-lighthouse { position: absolute; width: 2.8rem; font-size: .8rem; }
.teaser-tree { top: 21%; left: 7%; }
.teaser-house { top: 19%; left: 33%; }
.teaser-lighthouse { top: 14%; right: 0; width: 2.35rem; }
.teaser-ferry {
    position: absolute;
    z-index: 1;
    top: 73%;
    left: 58%;
    width: 1.45rem;
    height: .58rem;
    border-radius: 75% 100% 70% 50%;
    background: #f2d896;
    box-shadow: inset 0 -.17rem #ce7660, -1.05rem .15rem 0 -.18rem #a2cec3;
    transform: rotate(-16deg);
}
.inselpost-teaser--animate .teaser-ferry {
    animation: inselpost-sail 4.5s cubic-bezier(.19,.62,.45,1) both;
}
.teaser-ferry > span {
    position: absolute;
    left: 26%;
    bottom: 60%;
    width: 43%;
    height: 60%;
    border-radius: .2rem .2rem 0 0;
    background: #fff3cd;
}
.teaser-content { display: grid; gap: .12rem; padding: .55rem 0; }
.teaser-content strong { font-family: Georgia, serif; font-size: clamp(1.33rem, 2.6vw, 1.75rem); line-height: 1; }
.teaser-content > span { color: #d6e9de; font-size: .85rem; line-height: 1.35; }
.teaser-action { margin-inline-end: 1rem; font-size: .9rem; font-weight: 700; white-space: nowrap; }
.teaser-action span { color: #ffcd80; margin-left: .2rem; }
@keyframes inselpost-sail {
    from { transform: translate(-3.9rem, .45rem) rotate(-8deg); }
    to { transform: rotate(-16deg); }
}
@media (max-width: 470px) {
    .inselpost-teaser { grid-template-columns: 5.4rem minmax(0, 1fr) auto; gap: .55rem; }
    .teaser-art { min-height: 5.5rem; }
    .teaser-tree { left: 0; }
    .teaser-house { left: 28%; }
    .teaser-lighthouse { right: -.55rem; top: 12%; }
    .teaser-action { margin-inline-end: .6rem; font-size: .78rem; }
    .teaser-action span { display: none; }
}
@media (prefers-reduced-motion: reduce) {
    .inselpost-teaser { transition: none; }
    .inselpost-teaser--animate .teaser-ferry { animation: none; }
}
</style>
