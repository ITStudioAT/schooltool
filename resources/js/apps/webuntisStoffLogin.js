import '../bootstrap.js'
import '../../css/admin.css'

import { createApp, h } from 'vue'
import { VApp, VMain } from 'vuetify/components'
import vuetify from '../../plugins/admin.js'
import WebUntisOnlineStatus from '../pages/admin/teaching/overview/components/WebUntisOnlineStatus.vue'

const root = document.querySelector('#webuntis-stoff-login')
const { courseDateId, operation } = root.dataset

createApp({
    render: () => h(VApp, null, () => h(VMain, null, () => h(WebUntisOnlineStatus, {
        courseDateId: Number(courseDateId),
        operation,
    }))),
}).use(vuetify).mount(root)
