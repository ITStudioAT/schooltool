export const adminTileColorSchemes = [
    { value: 'light', label: 'Hell' },
    { value: 'navy', label: 'Nachtblau' },
    { value: 'sand', label: 'Sand' },
    { value: 'petrol', label: 'Petrol' },
    { value: 'plum', label: 'Pflaume' },
]

export function normalizeAdminTileColorScheme(value) {
    return adminTileColorSchemes.some((scheme) => scheme.value === value) ? value : 'light'
}
