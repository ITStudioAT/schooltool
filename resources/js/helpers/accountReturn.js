function positiveInteger(value) {
    return typeof value === 'string' && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) && Number(value) > 0
        ? Number(value)
        : null
}

export function accountReturnQuery(id, store, editing = false) {
    return {
        account: String(id),
        account_detail: editing ? '1' : undefined,
        account_page: store.meta?.current_page > 1 ? String(store.meta.current_page) : undefined,
        account_search: store.search_string || undefined,
        account_role: store.role || undefined,
    }
}

export function accountReturnSelection(query) {
    const id = positiveInteger(query?.account)
    if (!id) return null

    return {
        id,
        editing: query.account_detail === '1',
        page: positiveInteger(query.account_page),
        search: typeof query.account_search === 'string' ? query.account_search : '',
        role: typeof query.account_role === 'string' ? query.account_role : '',
    }
}
