<template>
    <button
        type="button"
        class="game-sound-toggle"
        role="switch"
        aria-label="Spielton"
        :aria-checked="gameSoundEnabled"
        :title="gameSoundEnabled ? 'Ton ausschalten' : 'Ton einschalten'"
        @click="toggleGameSound">
        <v-icon :icon="gameSoundEnabled ? 'mdi-volume-high' : 'mdi-volume-off'" size="22" aria-hidden="true" />
    </button>
</template>

<script setup>
import { gameSoundEnabled, toggleGameSound } from './gameSound.js'
</script>

<style scoped>
button.game-sound-toggle[aria-checked] {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    min-width: 44px;
    min-height: 44px;
    padding: 0;
    border: 1px solid #799e91;
    border-radius: 7px;
    background: #dceee4;
    color: #173c34;
    font: 650 0.9rem/1.2 "Segoe UI", sans-serif;
    white-space: nowrap;
    cursor: pointer;
    touch-action: manipulation;
}

button.game-sound-toggle[aria-checked="false"] {
    border-color: #9aa8aa;
    background: #eef0ed;
    color: #415354;
}

button.game-sound-toggle[aria-checked]:hover {
    border-color: #427c6d;
    background: #d3e4dc;
}

button.game-sound-toggle:focus-visible {
    outline: 3px solid #08786d;
    outline-offset: 3px;
}
</style>
