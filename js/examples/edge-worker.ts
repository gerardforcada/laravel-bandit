import { assign, getCookie, setCookie } from '@forcada/laravel-bandit';

const SNAPSHOTS = 'https://example.com/bandit/snapshots';

export default {
    async fetch(request: Request): Promise<Response> {
        const snapshots = await fetch(SNAPSHOTS)
            .then((response) => response.json())
            .then((body) => body.experiments)
            .catch(() => ({}));

        const cookies = request.headers.get('Cookie');
        const { value, changed } = assign(getCookie(cookies, 'bandit'), snapshots);

        if (!changed) {
            return fetch(request);
        }

        // The cache and the application see the request as if the visitor already held the variants.
        const headers = new Headers(request.headers);
        headers.set('Cookie', setCookie(cookies, 'bandit', value));

        const response = await fetch(new Request(request, { headers }));
        const copy = new Response(response.body, response);
        copy.headers.append('Set-Cookie', `bandit=${value}; Max-Age=2592000; Path=/; SameSite=Lax; Secure`);

        return copy;
    },
};
