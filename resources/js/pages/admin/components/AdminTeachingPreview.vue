<template>
    <section class="admin-teaching-preview" aria-labelledby="admin-teaching-preview-examples">
        <h2 id="admin-teaching-preview-examples">Beispielkacheln</h2>
        <div class="admin-teaching-preview__cards">
            <article v-for="example in examples" :key="example.title" class="admin-teaching-preview__card">
                <v-icon :icon="example.icon" aria-hidden="true" />
                <h3>{{ example.title }}</h3>
            </article>
        </div>
    </section>
</template>

<script setup>
const examples = [
    { title: 'Unterricht planen', icon: 'mdi-calendar-edit' },
    { title: 'Material vorbereiten', icon: 'mdi-folder-open-outline' },
    { title: 'Aufgaben im Blick', icon: 'mdi-clipboard-check-outline' },
]
</script>

<style scoped>
.admin-teaching-preview {
    max-width: 1440px;
    margin-inline: auto;
    padding: 22px clamp(15px, 4vw, 56px) 25px;
    color: var(--v4-ink);
}
.admin-teaching-preview h2 { margin-bottom: 12px; font-size: 1.25rem; }
.admin-teaching-preview__cards {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
}
.admin-teaching-preview__card {
    display: grid;
    align-content: start;
    gap: 5px;
    padding: 16px;
    border: 1px solid var(--v4-line);
    border-radius: 9px;
    background: var(--v4-card);
}
.admin-teaching-preview__card .v-icon {
    width: 36px;
    height: 36px;
    margin-bottom: 4px;
    border-radius: 7px;
    color: var(--v4-teaching-ink);
    background: var(--v4-teaching-tint);
    font-size: 21px;
}
.admin-teaching-preview__card h3 { font-size: 1.05rem; line-height: 1.25; }
@media (max-width: 700px) {
    .admin-teaching-preview__cards { grid-template-columns: 1fr; }
}
</style>
