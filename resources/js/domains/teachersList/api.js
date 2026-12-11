import {
    confirmImport,
    deleteTeachers,
    importStatus,
    index,
    previewDeleteTeachers,
    store,
    update,
    upload,
} from '@/actions/App/Http/Controllers/Admin/TeachersListController'

export const teachersListApi = Object.freeze({
    index: () => index.url(),
    store: () => store.url(),
    update: (teacher) => update.url(teacher),
    previewDeleteTeachers: () => previewDeleteTeachers.url(),
    deleteTeachers: () => deleteTeachers.url(),
    importStatus: () => importStatus.url(),
    confirmImport: () => confirmImport.url(),
    upload: () => upload.url(),
})
