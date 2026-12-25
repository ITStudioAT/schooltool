<template>
    <article class="database-lab" :aria-labelledby="headingId">
        <header class="lab-header">
            <div>
                <h1 :id="headingId">{{ title }}</h1>
                <p v-if="subtitle">{{ subtitle }}</p>
            </div>
            <slot name="actions" />
        </header>

        <slot />
    </article>
</template>

<script setup>
defineProps({
    title: { type: String, required: true },
    headingId: { type: String, required: true },
    subtitle: { type: String, default: '' },
})
</script>

<style scoped>
.database-lab {
    --ink: #193247;
    --muted: #4a6374;
    --line: #cddbe4;
    --accent: #006b70;
    --active: #e0f3f0;
    --mono: 'Cascadia Code', Consolas, monospace;
    width: min(100%, 1376px);
    margin-inline: auto;
    padding: clamp(14px, 2.4vw, 32px);
    border: 1px solid var(--line);
    border-radius: 20px;
    background: #f5f8fa;
    color: var(--ink);
    font: 1rem/1.5 'Segoe UI', sans-serif;
}
.database-lab :is(h1, h2, h3, p, pre, figure, dl, dd, ol) { margin: 0; }
.lab-header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 20px; }
.lab-header h1 { font-size: clamp(1.95rem, 3.9vw, 3.45rem); line-height: 1.07; letter-spacing: -.05em; font-weight: 780; white-space: pre-line; }
.lab-header p { padding-top: 5px; color: var(--muted); }
:slotted(.pdf-download) { display: inline-flex; align-items: center; text-decoration: none; }

@media (max-width: 550px) {
    .lab-header { margin-bottom: 9px; }
}
</style>
