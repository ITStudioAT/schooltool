<template>
    <header class="admin-tile-page-header" :class="{ 'admin-tile-page-header--compact': compact }">
        <div>
            <h1>{{ title }}</h1>
            <p v-if="subtitle">{{ subtitle }}</p>
        </div>
        <slot />
    </header>
</template>

<script setup>
defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
    compact: { type: Boolean, default: false },
})
</script>

<style scoped>
.admin-tile-page-header {
    display: flex;
    min-height: 150px;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 24px clamp(16px, 3vw, 32px);
    border-radius: 14px;
    color: white;
    background:
        linear-gradient(90deg, var(--v4-hero, #112e24) 38%, transparent 76%),
        repeating-linear-gradient(90deg, transparent 0 39px, var(--v4-hero-grid, #c1e3cc28) 39px 40px),
        repeating-linear-gradient(0deg, transparent 0 39px, var(--v4-hero-grid, #c1e3cc28) 39px 40px),
        var(--v4-hero, #112e24);
}

.admin-tile-page-header h1 {
    font-size: clamp(2rem, 3.55vw, 3.2rem);
    font-weight: 720;
    line-height: 1.06;
    letter-spacing: -.045em;
}

.admin-tile-page-header p {
    margin-top: 9px;
    color: var(--v4-hero-muted, #d6e7dc);
    font-weight: 550;
}

.admin-tile-page-header--compact { min-height: 127px; }
.admin-tile-page-header--compact h1 { font-size: clamp(2rem, 3.55vw, 2.65rem); }

@media (max-width: 700px) {
    .admin-tile-page-header { align-items: stretch; flex-direction: column; justify-content: center; }
}
</style>
