<template>
    <svg viewBox="0 0 450 280" class="nh-duo" aria-hidden="true" focusable="false">
        <g fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <path d="M37 73q12-2 14-17 2 15 15 17-13 3-15 17-2-14-14-17Z" />
            <path d="M366 79l15-18m-5 30 25-8M351 72l2-18" />
            <path d="M82 220q-27 4-36-14c-10-22 8-27 10-13 3 19-30 20-40 3" />
        </g>
        <g stroke="var(--nh-ink)" stroke-width="4" stroke-linecap="round" stroke-linejoin="round">
            <g transform="rotate(-13 161 129)">
                <path fill="var(--nh-lime)"
                    d="M168 51l20-29q9-10 14 2l6 36 32-19q13-6 12 9l-9 37 35-2q18-1 6 13l-25 28 31 16q14 8-3 15l-34 9
                    18 31q9 15-7 12l-35-9 2 35q2 15-12 8l-29-24-14 32q-6 12-14 1l-14-33-29 22q-12 8-11-8l3-36-35 9
                    q-14 2-6-10l20-31-34-12q-14-6-1-13l30-15-23-27q-11-14 5-12l36 3-8-36q-2-16 12-10l29 18 7-35q5-15 13-1Z" />
                <ellipse cx="149" cy="114" rx="18" ry="28" fill="white" />
                <ellipse cx="190" cy="114" rx="18" ry="28" fill="white" />
                <g fill="var(--nh-ink)" stroke="none">
                    <ellipse cx="155" cy="119" rx="8" ry="14" />
                    <ellipse cx="196" cy="119" rx="8" ry="14" />
                </g>
                <path d="M157 158q15 24 33 0" fill="none" stroke-width="6" />
            </g>
            <g transform="rotate(13 303 151)">
                <rect x="239" y="58" width="126" height="184" rx="63" fill="#ff896e" />
                <path d="M251 132q10-25 23-5m18 0q11-24 23 0" fill="none" stroke-width="6" />
                <path d="M270 151q16 13 29-3-7 43-29 3Z" fill="var(--nh-ink)" />
                <path d="M320 142l3-5m5 5 3-5" fill="none" stroke-width="3" />
            </g>
            <path fill="#fffdf3" d="M211 201q-33-28-105-24l8 13 91 33 108-31 6-14q-67-1-108 23Z" />
            <path fill="#c1b2ff" d="M212 214q-44-31-120-26l22 60q54-2 98 19 43-20 99-19l22-60q-76-5-121 26Z" />
            <path d="M212 214v51" fill="none" />
            <path d="M141 205l5 13q15 1 32 7l-4-13q-19-6-33-7Z" fill="#fffdf3" stroke-width="3" />
            <path fill="var(--nh-lime)" d="M107 212q19 0 19 15t-22 15q-16-2-17-16-1-13 20-14Z" />
            <path fill="#ff896e" d="M320 212q-19 0-19 15t22 15q16-2 17-16 1-13-20-14Z" />
        </g>
        <path fill="var(--nh-lime)" d="M372 199q24-2 27-32 4 29 28 32-26 4-28 33-3-30-27-33Z" />
        <circle cx="280" cy="29" r="6" fill="#ff896e" />
    </svg>
</template>

<style scoped>
.nh-duo {
    --nh-ink: #211941;
    --nh-lime: #d9ff67;
    width: min(41%, 430px);
    position: absolute;
    right: 3%;
    top: 50%;
    transform: translateY(-50%);
}
@media (max-width: 720px) {
    .nh-duo { width: 35%; right: 0; top: 16px; transform: none; }
}
</style>
