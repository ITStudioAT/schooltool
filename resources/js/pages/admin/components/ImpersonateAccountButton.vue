<template>
    <v-btn v-if="canOpen" type="button" min-height="44" variant="tonal" color="primary"
        prepend-icon="mdi-account-switch-outline" :block="block" :loading="opening"
        :disabled="disabled || opening || Boolean(impersonationTransition)" @click.stop="openAccount">
        Account öffnen
    </v-btn>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { impersonationTransition } from '@/helpers/impersonationTransition'
import { useAdminStore } from '@/stores/admin/AdminStore'

const props = defineProps({
    account: Object,
    teachingCourseId: [Number, String],
    returnQuery: Object,
    block: Boolean,
    disabled: Boolean,
})

const admin = useAdminStore()
const route = useRoute()
const router = useRouter()
const opening = ref(false)
const accountId = computed(() => Number(props.account?.id))
const canOpen = computed(() => {
    const config = admin.config
    return config?.roles?.includes('super_admin')
        && Boolean(config.user?.id) && !config.impersonation?.is_impersonating
        && Number.isSafeInteger(accountId.value) && accountId.value > 0
        && accountId.value !== Number(config.user.id) && props.account.is_active === true
})

async function openAccount() {
    if (!canOpen.value || props.disabled || opening.value || impersonationTransition.value) return

    opening.value = true
    try {
        const returnUrl = route && router
            ? router.resolve({ path: route.path, query: { ...route.query, ...props.returnQuery }, hash: route.hash }).href
            : undefined
        await admin.startImpersonation(accountId.value, {
            returnUrl,
            openAccount: true,
            ...(props.teachingCourseId ? { teachingCourseId: props.teachingCourseId } : {}),
        })
    } finally {
        opening.value = false
    }
}
</script>
