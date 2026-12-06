<template>
    <canvas ref="icon" class="ghost-man-icon" width="128" height="128" aria-hidden="true"></canvas>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { paintGhostManCharacter } from './ghostManCharacters.js'

const icon = ref(null)

onMounted(() => {
    const canvas = icon.value
    paintGhostManCharacter(canvas.getContext('2d'), 'player', 64, 64, 128 / 34)
})
</script>

<style scoped>
.ghost-man-icon {
    display: block;
    flex: none;
    width: 1em;
    height: 1em;
}
</style>
