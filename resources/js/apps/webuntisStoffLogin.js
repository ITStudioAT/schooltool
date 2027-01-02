import '../bootstrap.js'
import '../../css/admin.css'

import { createApp, defineAsyncComponent, h } from 'vue'
import { VApp, VMain } from 'vuetify/components'
import vuetify from '../../plugins/admin.js'
import WebUntisOnlineStatus from '../pages/admin/teaching/overview/components/WebUntisOnlineStatus.vue'

const root = document.querySelector('#webuntis-stoff-login')
const { courseDateId, courseId, operation, purpose } = root.dataset
const openLessons = purpose === 'open-lessons'
const Login = openLessons
    ? defineAsyncComponent(() => import('../pages/admin/teaching/webuntis/WebUntisOpenLessonsLogin.vue'))
    : WebUntisOnlineStatus
const loginProps = openLessons ? { courseId: Number(courseId) || undefined } : { courseDateId: Number(courseDateId), operation }

createApp({
    render: () => h(VApp, null, () => h(VMain, null, () => h(Login, loginProps))),
}).use(vuetify).mount(root)
