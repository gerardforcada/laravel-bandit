import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    resolve: {
        alias: { '@forcada/laravel-bandit': fileURLToPath(new URL('./src/index.ts', import.meta.url)) },
    },
    test: {
        environment: 'jsdom',
        environmentOptions: { jsdom: { url: 'https://shop.test/' } },
        coverage: {
            provider: 'v8',
            include: ['src/**', 'examples/**'],
            // Type declarations only: nothing in it runs.
            exclude: ['src/types.ts'],
            reporter: ['text', 'lcovonly'],
            thresholds: { statements: 100, branches: 100, functions: 100, lines: 100 },
        },
    },
});
