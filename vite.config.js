import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/inspection.css', 'resources/js/app.js', 'resources/css/work-areas.css', 'resources/js/work-areas.js', 'resources/css/shifts.css', 'resources/js/shifts.js', 'resources/js/aturan-konversi.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});