import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
    base: '/build/',
    publicDir: false,
    plugins: [react(), tailwindcss()],
    build: {
        outDir: 'public/build',
        manifest: 'manifest.json',
        rollupOptions: {
            input: ['frontend/admin/main.tsx', 'frontend/portal/main.ts'],
        },
    },
})
