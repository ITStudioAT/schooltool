const previewLayouts = ['original', 'focus', '2027', '2028', 'lichtglas']

export function resolveAdminLoginLayout(value) {
    return previewLayouts.includes(value) ? value : '2027'
}

export function hasLocalAdminLoginPreview() {
    return document.querySelector('meta[name="schooltool-local-admin-login-v4"]')?.content === 'enabled'
}
