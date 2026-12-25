<template>
    <svg
        v-if="layout === '2027'"
        class="login-2027-art"
        viewBox="0 0 1440 820"
        preserveAspectRatio="xMidYMid slice"
        aria-hidden="true"
        focusable="false">
        <defs>
            <pattern id="login-2027-lines" width="5" height="5" patternUnits="userSpaceOnUse">
                <path d="M.5 0v5" stroke="#151310" stroke-opacity=".48" />
            </pattern>
            <path
                id="login-2027-fold"
                d="M-98 812 278 350C398 203 500 222 608 308l105 84c65 52 117 44 179-28L1289-95h-86L845 313c-41 47-80 51-125 15l-104-84c-154-123-315-121-470 64L-274 812Z" />
        </defs>
        <path d="M0 217h1440M0 602h1440M274 0v820m892-820v820" fill="none" stroke="#e8e1ce" stroke-opacity=".13" />
        <circle cx="1166" cy="602" r="152" fill="none" stroke="#e8e1ce" stroke-opacity=".32" />
        <circle cx="274" cy="217" r="152" fill="none" stroke="#e8e1ce" stroke-opacity=".32" />
        <g transform="translate(1440 820) rotate(180)">
            <use href="#login-2027-fold" fill="#d9d3be" />
            <use href="#login-2027-fold" fill="url(#login-2027-lines)" />
        </g>
        <use href="#login-2027-fold" fill="#fb6532" />
        <use href="#login-2027-fold" fill="url(#login-2027-lines)" />
        <path d="M274 205v24m-12-12h24m880 373v24m-12-12h24" stroke="#e8e1ce" />
    </svg>
    <svg
        v-else
        class="login-2028-art"
        viewBox="0 0 640 330"
        preserveAspectRatio="xMaxYMid slice"
        aria-hidden="true"
        focusable="false">
        <defs>
            <pattern id="login-2028-grid" width="32" height="32" patternUnits="userSpaceOnUse">
                <path d="M32 0H0v32" fill="none" stroke="#1b4b42" stroke-opacity=".19" />
            </pattern>
        </defs>
        <path fill="url(#login-2028-grid)" d="M0 0h640v330H0z" />
        <path d="M99 315 350 22l226 52-242 244Z" fill="#ecfdf5" fill-opacity=".72" />
        <path d="m212 287 194-242 148 41-183 203Z" fill="#18554b" />
        <path d="m406 45 47 9-190 234-51-1Z" fill="#0b332d" />
        <path d="m207 218 212-22 158 44-229 36Z" fill="#e1fc64" />
        <path d="m207 218 141 58 229-36v21l-229 36-141-61Z" fill="#3c796f" />
        <path d="m314 191 152-169 97 25-145 148Z" fill="#fbfff9" />
        <path d="m418 195 145-148v17L418 216l-104-12v-13Z" fill="#75ada3" />
        <path d="M93 70h58m-29-29v58M582 304h24m-12-12v24" fill="none" stroke="#18554b" />
        <circle cx="605" cy="106" r="13" fill="#e1fc64" stroke="#18554b" />
    </svg>
</template>

<script setup>
defineProps({
    layout: { type: String, required: true },
})
</script>
