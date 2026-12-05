import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    // The build must not read laravel/.env: on the server that file is the
    // secrets file, owned by www-data and mode 600, while `npm run build` runs
    // as the deploy user — Vite (and laravel-vite-plugin) would die with EACCES
    // before migrate/config:cache ever ran. The only value the frontend wants
    // is VITE_APP_NAME, which deploy.sh passes through the process environment.
    // `resources/` is a real directory that never holds a .env file.
    envDir: "resources",
    plugins: [
        laravel({
            input: 'resources/js/app.js',
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
});
