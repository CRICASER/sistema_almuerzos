import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import path from 'node:path';

export default defineConfig({
  // Produccion: el build se sirve desde htdocs/sistema_almuerzos/frontend/dist/.
  // Sin este 'base', index.html pide /assets/index-*.js en la RAIZ del sitio;
  // Apache responde ahi el 404 en HTML y el navegador bloquea el modulo por
  // tipo MIME no permitido ("text/html"). Con el base, todos los chunks
  // (assets/*.js y assets/*.css) se resuelven bajo
  // /sistema_almuerzos/frontend/dist/assets/ y los deep links de la SPA
  // coinciden con el RewriteBase del .htaccess.
  base: '/sistema_almuerzos/frontend/dist/',
  plugins: [react(), tailwindcss()],
  resolve: {
    alias: {
      '@': path.resolve(__dirname, './src'),
    },
  },
  server: {
    port: 5173,
    proxy: {
      '/api': {
        target: 'http://127.0.0.1/sistema_almuerzos',
        changeOrigin: true,
      },
    },
  },
  build: {
    outDir: 'dist',
    sourcemap: false,
    rollupOptions: {
      output: {
        manualChunks(id) {
          if (id.includes('node_modules')) {
            if (id.includes('react') || id.includes('react-dom')) {
              return 'vendor-react';
            }
            if (id.includes('html5-qrcode')) {
              return 'vendor-qr';
            }
            if (id.includes('zod') || id.includes('@tanstack') || id.includes('lucide-react')) {
              return 'vendor-utils';
            }
          }
        },
      },
    },
  },
});
