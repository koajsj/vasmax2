import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
    base: '/build/',
    plugins: [react(), vue(), tailwindcss()],
    build: {
        outDir: 'public/build',
        manifest: 'manifest.json',
        rollupOptions: {
            input: ['frontend/admin/main.tsx', 'frontend/user/main.ts'],
        },
    },
})
