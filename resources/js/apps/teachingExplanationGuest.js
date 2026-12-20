import { createApp } from 'vue'
import vuetify from '../../plugins/homepage.js'
import TeachingExplanationGuest from '@/pages/components/TeachingExplanationGuest.vue'

createApp(TeachingExplanationGuest).use(vuetify).mount('#explanation-guest')
