export function sessionNavigationTarget(error, location) {
    const response = error?.response;
    if (!response?.config?.url) return null;

    const requestUrl = new URL(response.config.url, response.config.baseURL || location.origin);
    if (requestUrl.origin !== location.origin) return null;

    if ([401, 409].includes(response.status) && response.headers?.['x-schooltool-impersonation-ended'] === '1') {
        const redirect = response.data?.redirect;
        if (typeof redirect === 'string' && /^\/admin(?:[/?#]|$)/.test(redirect)) {
            const target = new URL(redirect, location.origin);
            if (target.origin === location.origin) return redirect;
        }
    }

    if (response.status !== 401 || response.headers?.['x-schooltool-login-required'] !== '1') return null;

    const path = location.pathname.replace(/\/+$/, '');
    if (/^\/admin(?:\/|$)/.test(path)
        && !/^\/admin\/(?:login|unknown_password|register|email_verification|kontowiederherstellung|authenticator-neueinrichtung)(?:\/|$)/.test(path)) {
        return '/admin/login';
    }

    if (/^\/student\/(?:overview|password|profile|course)(?:\/|$)/.test(path)
        || /^\/students-timetables\/(?:overview(?:-v[12])?|create|password|profile)(?:\/|$)/.test(path)
        || path.startsWith('/learning-materials/course/')) {
        return '/';
    }

    return null;
}
