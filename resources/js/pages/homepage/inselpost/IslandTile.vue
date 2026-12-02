<template>
    <span class="tile-art" :class="`tile-art--${type}`" aria-hidden="true">
        <span class="piece-base"></span>
        <span class="piece-top"></span>
        <span class="piece-detail"></span>
    </span>
</template>

<script setup>
defineProps({ type: { type: String, required: true } })
</script>

<style scoped>
.tile-art { position: relative; display: block; width: 100%; aspect-ratio: 1; pointer-events: none; }
.tile-art > span { position: absolute; }

.tile-art--house .piece-base,
.tile-art--cafe .piece-base {
    inset: 43% 25% 19%;
    background: #fae3aa;
    border-radius: 0 0 12% 12%;
    box-shadow: .14em .19em #21463a42, inset 0 -.16em #d9a96f;
}
.tile-art--house .piece-top,
.tile-art--cafe .piece-top {
    inset: 18% 17% 48%;
    background: linear-gradient(150deg, #ed9960 48%, #b54c3b 49%);
    clip-path: polygon(50% 0, 100% 100%, 0 100%);
}
.tile-art--house .piece-detail,
.tile-art--cafe .piece-detail {
    inset: 63% 31% 26% 57%;
    background: #35666c;
    border-radius: 15%;
    box-shadow: -.72em -.05em #32626a;
}
.tile-art--cafe .piece-top { background: linear-gradient(150deg, #9f72bd 48%, #674c91 49%); }
.tile-art--cafe .piece-detail {
    inset: 51% 25% 38%;
    background: repeating-linear-gradient(90deg, #625097 0 18%, #fff0c6 18% 36%);
    box-shadow: 0 .11em #6b517590;
}

.tile-art--orchard .piece-base {
    inset: 25% 16% 21%;
    border-radius: 48%;
    background: #408152;
    box-shadow: .1em .2em #2f594a82;
}
.tile-art--orchard .piece-top {
    inset: 14% 20% 45% 21%;
    background: #72ac51;
    border-radius: 54% 46% 52% 48%;
}
.tile-art--orchard .piece-detail {
    inset: 32% 38% 55% 49%;
    background: #ffe085;
    border-radius: 50%;
    box-shadow: -.61em .23em #efae60, .46em .51em #fbc86a, -.42em .68em #ed9664;
}

.tile-art--garden .piece-base {
    inset: 24% 19% 23%;
    border: .14em solid #ead8a2;
    border-radius: 20%;
    background: repeating-linear-gradient(110deg, #744858 0 13%, #915a5b 13% 26%);
    box-shadow: .1em .17em #3d5e43a6;
}
.tile-art--garden .piece-detail {
    inset: 31% 31% 32%;
    background: radial-gradient(circle, #faac7e 0 37%, transparent 42%) 0 0 / 50% 50%;
}

.tile-art--harbor .piece-base,
.tile-art--pier .piece-base {
    inset: 48% 13% 17%;
    background: #285d6e;
    border-radius: 50%;
}
.tile-art--harbor .piece-top,
.tile-art--pier .piece-top {
    inset: 44% 15% 34%;
    border-radius: 12%;
    background: repeating-linear-gradient(90deg, #ffdb9c 0 16%, #b17b56 16% 22%);
    box-shadow: 0 .15em #513f49;
    transform: rotate(-12deg);
}
.tile-art--harbor .piece-detail,
.tile-art--pier .piece-detail {
    inset: 23% 42% 52% 27%;
    background: #fff1c8;
    clip-path: polygon(57% 0, 63% 0, 63% 73%, 100% 73%, 79% 100%, 0 100%, 15% 73%, 57% 73%, 24% 62%);
}
.tile-art--pier .piece-detail { background: #e28d67; }

.tile-art--market .piece-base,
.tile-art--stage .piece-base {
    inset: 32% 18% 18%;
    background: #d3a372;
    border-radius: 18%;
    box-shadow: 0 .14em #916344, .15em .19em #3d5e4378;
}
.tile-art--market .piece-top,
.tile-art--stage .piece-top {
    inset: 20% 13% 46%;
    background: repeating-linear-gradient(105deg, #f8d375 0 21%, #ba5948 21% 40%);
    border-radius: 14% 14% 21% 21%;
    box-shadow: 0 .15em #793c46a8;
}
.tile-art--market .piece-detail,
.tile-art--stage .piece-detail {
    inset: 60% 27% 26% 62%;
    background: #9c4d42;
    border-radius: 30%;
    box-shadow: -.72em 0 #e7cc7c;
}
.tile-art--stage .piece-top { background: linear-gradient(130deg, #8b759d 48%, #62517a 49%); }
.tile-art--stage .piece-detail { background: #f7db89; box-shadow: -.72em 0 #f7db89; }

.tile-art--lighthouse .piece-base {
    inset: 18% 31% 18%;
    background: repeating-linear-gradient(0deg, #faedc8 0 30%, #c96a58 30% 50%);
    clip-path: polygon(36% 0, 64% 0, 100% 100%, 0 100%);
}
.tile-art--lighthouse .piece-top {
    inset: 12% 33% 67%;
    background: #773c4c;
    clip-path: polygon(50% 0, 100% 76%, 83% 100%, 17% 100%, 0 76%);
}
.tile-art--lighthouse .piece-detail {
    inset: 31% 42% 58%;
    background: #ffe08b;
    box-shadow: 0 0 .48em .11em #fbd272;
    border-radius: 40%;
}
</style>
