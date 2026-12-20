import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
  base: './',
  plugins: [react()],
  server: {
    port: 3000,
    proxy: {
      '/api.php': {
        target: 'http://localhost:8000',
        changeOrigin: true,
      },
      '/dashboard.php': {
        target: 'http://localhost:8000',
        changeOrigin: true,
      },
      '/dashboard_settings.php': {
        target: 'http://localhost:8000',
        changeOrigin: true,
      },
      '/admin.php': {
        target: 'http://localhost:8000',
        changeOrigin: true,
      },
    },
  },
  build: {
    outDir: '../public/app',
    emptyOutDir: true,
  },
});
