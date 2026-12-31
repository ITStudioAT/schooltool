<template>
    <nav class="licence-area-nav mb-3" aria-label="Lizenzart">
        <RouterLink to="/admin/lizenzverwaltung?panel=school-licences" class="licence-area-nav__link">
            Schullizenzen
        </RouterLink>
        <RouterLink to="/admin/userlizenzen" class="licence-area-nav__link">
            User-Lizenzen
        </RouterLink>
    </nav>
</template>

<style scoped>
.licence-area-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.licence-area-nav__link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 44px;
    padding-inline: 14px;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    font-weight: 650;
    text-decoration: none;
}

.licence-area-nav__link:hover {
    border-color: currentColor;
}

.licence-area-nav__link[aria-current='page'] {
    background: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
}

.licence-area-nav__link:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}
</style>
