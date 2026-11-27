import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    resolve: {
        alias: { '@forcada/laravel-bandit': fileURLToPath(new URL('./src/index.ts', import.meta.url)) },
    },
    test: {
        environment: 'jsdom',
        environmentOptions: { jsdom: { url: 'https://shop.test/' } },
    },
});
