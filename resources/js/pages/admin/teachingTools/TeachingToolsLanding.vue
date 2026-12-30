<template>
    <section class="teaching-landing" aria-labelledby="teaching-landing-title">
        <header class="teaching-landing__hero">
            <img class="teaching-landing__image" :src="labImage" alt="" />
            <h2 id="teaching-landing-title">Neues aus dem Unterrichtslabor</h2>
        </header>

        <div class="teaching-landing__highlights">
            <RouterLink v-for="highlight in highlights" :key="highlight.to" :to="highlight.to"
                class="teaching-landing__link" :class="`teaching-landing__link--${highlight.theme}`">
                <v-icon class="teaching-landing__icon" :icon="highlight.icon" aria-hidden="true" />
                <div>
                    <h3>{{ highlight.title }}</h3>
                    <p>{{ highlight.description }}</p>
                </div>
                <v-icon class="teaching-landing__arrow" icon="mdi-arrow-right" size="20" aria-hidden="true" />
            </RouterLink>
        </div>
    </section>
</template>

<script setup>
import labImage from '../../../../images/teaching-tools/teaching-tools-lab.webp'

const highlights = [
    {
        title: 'Button & LED - Teil 1',
        description: 'Schließe einen Taster am Raspberry Pi Pico an und steuere die LED mit MicroPython.',
        to: '/admin/teaching-tools/explanations/button-led',
        icon: 'mdi-chip',
        theme: 'pico',
    },
    {
        title: 'SQL-Werkstatt',
        description: 'Entwirf eigene Tabellen in SQLite und speichere SQL-Abfragen zur Wiederverwendung.',
        to: '/admin/teaching-tools/explanations/databases/workshop',
        icon: 'mdi-database-outline',
        theme: 'sql',
    },
]
</script>

<style scoped>
.teaching-landing {
    display: grid;
    gap: 12px;
    margin-block-start: 16px;
}

.teaching-landing__hero {
    position: relative;
    isolation: isolate;
    display: grid;
    align-items: center;
    min-height: clamp(244px, 30vw, 350px);
    overflow: hidden;
    border-radius: 14px;
    background: #28182f;
    color: #fff5ed;
}

.teaching-landing__image,
.teaching-landing__hero::after {
    position: absolute;
    inset: 0;
}

.teaching-landing__image {
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: 72% 57%;
    z-index: -2;
}

.teaching-landing__hero::after {
    content: '';
    z-index: -1;
    background: linear-gradient(90deg, #28182f 2%, rgba(40, 24, 47, .92) 28%, rgba(40, 24, 47, 0) 69%);
}

.teaching-landing__hero h2 {
    max-width: 17ch;
    margin: 0;
    padding: 24px clamp(24px, 5vw, 72px);
    box-sizing: content-box;
    font-size: clamp(1.95rem, 3.8vw, 3.625rem);
    font-weight: 750;
    line-height: 1.04;
    letter-spacing: -.045em;
    text-wrap: balance;
}

.teaching-landing__highlights {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}

.teaching-landing__link {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: clamp(10px, 1.7vw, 20px);
    padding: clamp(14px, 1.8vw, 22px);
    border: 1px solid var(--v4-line, #e1d8e4);
    border-radius: 12px;
    background: var(--v4-card, #fff);
    color: var(--v4-ink, #291e31);
    text-decoration: none;
}

.teaching-landing__link--pico {
    --highlight-accent: #842e4c;
    --highlight-tint: #f9e5e9;
}

.teaching-landing__link--sql {
    --highlight-accent: #185956;
    --highlight-tint: #e2f2ef;
}

.teaching-landing__link:hover {
    border-color: var(--highlight-accent);
}

.teaching-landing__link:hover h3 {
    text-decoration: underline;
    text-underline-offset: .18em;
}

.teaching-landing__link:focus-visible {
    outline: 2px solid var(--highlight-accent);
    outline-offset: 3px;
}

.teaching-landing__icon {
    width: 2.75rem;
    height: 2.75rem;
    border-radius: 9px;
    background: var(--highlight-tint);
    color: var(--highlight-accent);
}

.teaching-landing__arrow {
    color: var(--highlight-accent);
}

.teaching-landing__link h3 {
    margin: 0;
    font-size: 1.13rem;
    line-height: 1.25;
}

.teaching-landing__link p {
    margin: 4px 0 0;
    font-size: .9rem;
    line-height: 1.45;
    opacity: .84;
}

@media (max-width: 640px) {
    .teaching-landing__hero { min-height: 0; }
    .teaching-landing__hero h2 { grid-row: 1; padding: 22px 18px 10px; }
    .teaching-landing__hero::after { display: none; }

    .teaching-landing__image {
        position: static;
        height: auto;
        aspect-ratio: 2 / 1;
        object-position: 76% 50%;
        mask-image: linear-gradient(transparent, black 24%);
    }

    .teaching-landing__highlights { grid-template-columns: minmax(0, 1fr); }
}

@media (prefers-reduced-motion: no-preference) {
    .teaching-landing__image { animation: teaching-lab-reveal 700ms ease-out; }

    @keyframes teaching-lab-reveal {
        from { opacity: .65; }
        to { opacity: 1; }
    }
}
</style>
