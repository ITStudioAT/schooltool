import { createRouter, createWebHistory } from 'vue-router'

const Index = () => import('@/pages/homepage/index/Index.vue')
const Impressum = () => import('@/pages/homepage/index/Impressum.vue')
const Register = () => import('@/pages/homepage/register/Register.vue')
const Register_Part2 = () => import('@/pages/homepage/register/RegisterPart2.vue')
const Application_Error = () => import('@/pages/homepage/error/Error.vue')
const Student = () => import('@/pages/homepage/student/Student.vue')
const Nachhilfe = () => import('@/pages/homepage/nachhilfe/Nachhilfe.vue')
const StudentOverview = () => import('@/pages/homepage/student/overview/Overview.vue')
const StudentPassword = () => import('@/pages/homepage/student/password/Password.vue')
const StudentProfile = () => import('@/pages/homepage/student/profile/Profile.vue')
const StudentCourse = () => import('@/pages/homepage/student/overview/myCourse/MyCourse.vue')
const StudentNetworkTest = () => import('@/pages/homepage/student/overview/myCourse/StudentNetworkTest.vue')
const MultipleChoice = () => import('@/pages/homepage/multipleChoice/MultipleChoice.vue')
const NumberSystems = () => import('@/pages/homepage/student/numberSystems/NumberSystems.vue')
const SharedTeachingExplanation = () => import('@/pages/components/SharedTeachingExplanation.vue')
const StudentTimetables = () => import('@/pages/homepage/studentsTimetables/StudentTimetables.vue')
const StudentTimetablesOverview = () => import('@/pages/homepage/studentsTimetables/overview/Overview.vue')
const StudentTimetablesOverviewV2 = () => import('@/pages/homepage/studentsTimetables/overviewV2/OverviewV2.vue')
const StudentTimetablesPassword = () => import('@/pages/homepage/studentsTimetables/password/Password.vue')
const StudentTimetablesProfile = () => import('@/pages/homepage/studentsTimetables/profile/Profile.vue')
const Cashier = () => import('@/pages/homepage/cashier/Cashier.vue')
const Restaurant = () => import('@/pages/homepage/index/Restaurant.vue')
const Products = () => import('@/pages/homepage/index/Products.vue')
const SchooltoolIntroduction = import.meta.env.DEV && window.location.hostname === 'localhost'
    ? () => import('@/pages/homepage/index/SchooltoolIntroductionPreview.vue')
    : () => import('@/pages/homepage/index/SchooltoolIntroduction.vue')
const NotesDemo = () => import('@/pages/homepage/NotesDemo.vue')

const routes = [
    { path: '/learning-materials/curriculum/:material', component: SharedTeachingExplanation, props: { materialContext: 'curriculum' } },
    { path: '/learning-materials/teaching/:material', component: SharedTeachingExplanation, props: { materialContext: 'teaching' } },
    { path: '/learning-materials/course/:material', component: SharedTeachingExplanation, props: { materialContext: 'course' } },
    { path: '/', component: Index },
    { path: '/homepage/schooltool', name: 'schooltool-introduction', component: SchooltoolIntroduction },
    { path: '/homepage/products', component: Products },
    { path: '/homepage/impressum', component: Impressum },
    { path: '/homepage/register', component: Register },
    { path: '/homepage/register2', component: Register_Part2 },
    { path: '/homepage/error', component: Application_Error },
    { path: '/homepage/student', component: Student },
    { path: '/homepage/nachhilfe', component: Nachhilfe },
    { path: '/student', component: Student },
    { path: '/student/overview', component: StudentOverview },
    { path: '/student/password', component: StudentPassword },
    { path: '/student/profile', component: StudentProfile },
    { path: '/student/course/:id', component: StudentCourse },
    {
        path: '/student/course/:courseId/network-tests/:networkTest',
        name: 'student-network-test',
        component: StudentNetworkTest,
        props: true,
    },
    { path: '/student/multiple-choice/:attempt?', component: MultipleChoice },
    { path: '/student/games/number-systems/:run?', component: NumberSystems },
    { path: '/multiple-choice', component: MultipleChoice },
    { path: '/homepage/students-timetables', component: StudentTimetables },
    { path: '/students-timetables', component: StudentTimetables },
    { path: '/students-timetables/overview', component: StudentTimetablesOverviewV2 },
    { path: '/students-timetables/overview-v1', component: StudentTimetablesOverview },
    { path: '/students-timetables/overview-v2', component: StudentTimetablesOverviewV2 },
    { path: '/students-timetables/create', component: StudentTimetablesOverviewV2 },
    { path: '/students-timetables/create/results', component: StudentTimetablesOverviewV2 },
    { path: '/students-timetables/create/adoption', component: StudentTimetablesOverviewV2 },
    { path: '/students-timetables/password', component: StudentTimetablesPassword },
    { path: '/students-timetables/profile', component: StudentTimetablesProfile },
    { path: '/homepage/cashier', component: Cashier },
    { path: '/homepage/restaurant', component: Restaurant },
    { path: '/homepage/notes-demo', component: NotesDemo },
]

if (import.meta.env.DEV && window.location.hostname === 'localhost') {
    routes.push(
        {
            path: '/homepage/cta-vorschau',
            component: () => import('@/pages/homepage/index/SchooltoolLinkPreview.vue'),
        },
        {
            path: '/homepage/schooltool-entwurf',
            component: SchooltoolIntroduction,
        },
    )
}

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior(to, from, savedPosition) {
        if (savedPosition) return savedPosition

        if (
            to.path.startsWith('/students-timetables/')
            || to.path === '/homepage/nachhilfe'
            || to.name === 'schooltool-introduction'
            || (from.name === 'schooltool-introduction' && to.path === '/')
        ) {
            return { left: 0, top: 0 }
        }

        return undefined
    },
})

router.beforeEach(async (to, from, next) => {
    const isStudentArea = to.path === '/student'
        || to.path.startsWith('/student/')
        || to.path === '/homepage/student'
        || to.path === '/homepage/nachhilfe'

    if (isStudentArea) {
        try {
            const response = await axios.get('/api/admin/impersonation/status')
            if (response.data?.is_students_timetables_restricted === true) {
                next('/students-timetables/overview')
                return
            }
        } catch {
            // The server-side route and API middleware remain authoritative.
        }
    }

    next()
})

export default router
