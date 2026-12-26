<template>
    <svg viewBox="0 0 160 160" class="duo-badge" :class="{ 'duo-badge--muted': !earned }"
        aria-hidden="true" focusable="false" fill="none" stroke="#211941" stroke-width="5"
        stroke-linecap="round" stroke-linejoin="round">
        <g v-if="kind === 'spark'">
            <path :d="bolt" stroke="white" stroke-width="16" fill="white" />
            <path :d="bolt" fill="#ff896e" />
            <path d="M66 103 62 127 87 101Z" fill="#f4625b" stroke="none" />
            <path d="M76 30h25" stroke="#ffccae" stroke-width="7" />
            <g transform="rotate(7 80 74)">
                <path d="M56 69q7-15 17-3" stroke-width="6" />
                <ellipse cx="89" cy="60" rx="10" ry="13" fill="white" stroke-width="4" />
                <ellipse cx="86" cy="63" rx="5" ry="7" fill="#211941" stroke="none" />
                <path d="M65 81q12 4 23-2-9 20-23 2Z" fill="#211941" stroke-width="4" />
            </g>
            <path d="M20 46l12 4M38 22l7 12" stroke-width="6" />
            <path d="M122 101q2 13 14 15-12 2-14 14-2-12-14-14 12-2 14-15Z" fill="#d9ff67" stroke-width="4" />
        </g>

        <g v-else-if="kind === 'orbit'">
            <g transform="rotate(-16 80 80)">
                <circle cx="80" cy="80" r="48" stroke="white" stroke-width="16" />
                <ellipse cx="80" cy="84" rx="66" ry="24" stroke="white" stroke-width="24" />
                <ellipse cx="80" cy="84" rx="66" ry="24" stroke-width="14" />
                <ellipse cx="80" cy="84" rx="66" ry="24" stroke="#c1b2ff" stroke-width="6" />
                <circle cx="80" cy="80" r="48" fill="#4dd8bf" />
                <path d="M42 99q39 5 78-8-10 33-40 34-25 0-38-26Z" fill="#13a99e" stroke="none" />
                <path d="M58 48q8-6 21-7" stroke="#bafae3" stroke-width="6" />
                <path d="M42 61h76" />
                <path d="M48 61h26q0 17-13 17T48 61ZM87 61h26q0 17-13 17T87 61Z" fill="#211941" />
                <path d="m60 65-4 5m44-5-4 5" stroke="white" stroke-width="3" />
                <path d="M73 87q10 8 20-2" />
                <path d="M14 84a66 24 0 0 0 132 0" stroke-width="14" />
                <path d="M14 84a66 24 0 0 0 132 0" stroke="#c1b2ff" stroke-width="6" />
            </g>
            <circle cx="128" cy="31" r="10" fill="#ff896e" stroke-width="4" />
            <path d="M26 34v18m-9-9h18" />
            <circle cx="129" cy="119" r="5" fill="#211941" stroke="none" />
        </g>

        <g v-else-if="kind === 'nova'">
            <g v-for="(trail, index) in trails" :key="index">
                <path :d="trail.path" stroke="white" stroke-width="37" />
                <path :d="trail.path" stroke-width="26" />
                <path :d="trail.path" :stroke="trail.color" stroke-width="16" />
            </g>
            <g transform="rotate(-12 60 95)">
                <path :d="nova" fill="white" stroke="white" stroke-width="16" />
                <path :d="nova" fill="#c1b2ff" />
                <path d="M42 91q6-13 13 0m11 0q6-13 13 0" />
                <path d="M50 101q10 4 20 0-2 14-10 14t-10-14Z" fill="#211941" stroke-width="4" />
                <path d="m37 96-2 4m50-4-2 4" stroke="#ff684e" stroke-width="5" />
            </g>
            <path d="M30 22q2 12 13 14-11 2-13 14-2-12-13-14 11-2 13-14Z" fill="#d9ff67" stroke-width="4" />
            <path d="M114 119v19m-9-9h18" />
        </g>

        <g v-else>
            <g transform="rotate(-10 80 80)">
                <path :d="star" stroke="white" stroke-width="16" fill="white" />
                <path :d="star" fill="#d9ff67" />
                <path d="M43 122q32-17 73 0 3 12-7 8L80 116l-30 14q-8 3-7-8Z" fill="#bbeb42" stroke="none" />
                <path d="m70 44 7-13" stroke="white" stroke-width="6" />
                <g fill="white" stroke-width="4">
                    <ellipse cx="67" cy="73" rx="11" ry="15" />
                    <ellipse cx="93" cy="73" rx="11" ry="15" />
                </g>
                <g fill="#211941" stroke="none">
                    <ellipse cx="71" cy="76" rx="5" ry="8" />
                    <ellipse cx="97" cy="76" rx="5" ry="8" />
                </g>
                <path d="M69 96q11 15 23 0" stroke-width="6" />
                <path d="M52 91h5m46 0h5" stroke="#ff896e" stroke-width="7" />
            </g>
            <path d="M121 13q2 11 13 13-11 2-13 13-2-11-13-13 11-2 13-13Z" fill="#ff896e" stroke-width="4" />
            <circle cx="20" cy="111" r="5" fill="#211941" stroke="none" />
        </g>
    </svg>
</template>

<script setup>
defineProps({
    kind: { type: String, default: 'start', validator: kind => ['start', 'spark', 'orbit', 'nova'].includes(kind) },
    earned: Boolean,
})

const star = 'M70 24Q80 4 90 24l15 26 28 4q19 3 5 19l-21 21 4 30q2 19-15 11l-26-14-26 14q-17 8-15-11l4-30-21-21q-14-16 5-19l28-4Z'
const bolt = 'M71 22q4-6 11-6h44q12 0 5 11l-21 32h16q13 0 3 12l-62 67q-12 12-11-3l6-36H30q-13 0-7-12Z'
const nova = 'M54 52q6-18 12 0 8 26 35 35 19 6 0 13-27 7-35 37-6 18-12 0-8-30-35-37-19-7 0-13 27-9 35-35Z'
const trails = [
    { path: 'M65 104q27-16 67-17', color: '#4dd8bf' },
    { path: 'M57 94q33-35 76-40', color: '#d9ff67' },
    { path: 'M48 86q27-46 74-62', color: '#ff896e' },
]
</script>

<style scoped>
.duo-badge {
    display: block;
    width: 100%;
    height: auto;
    aspect-ratio: 1;
    filter: drop-shadow(0 1px 1.5px #21194140);
}
.duo-badge--muted {
    filter: saturate(.18) drop-shadow(0 1px 1px #21194130);
    opacity: .58;
}
</style>
