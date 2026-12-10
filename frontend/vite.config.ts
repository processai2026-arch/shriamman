import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react-swc'
import path from 'path'

export default defineConfig({
  plugins: [react()],
  resolve: { alias: { '@': path.resolve(__dirname, './src') } },
  build: {
    rollupOptions: {
      output: {
        onlyExplicitManualChunks: true,
        manualChunks(id) {
          const pkg = id.split('/node_modules/').slice(1).at(-1)?.match(/^(?:@[^/]+\/)?[^/]+/)?.[0]
          if (pkg === 'react' || pkg === 'react-dom' || pkg === 'scheduler') return 'react'
          if (pkg === 'react-router' || pkg === 'react-router-dom' || pkg === '@remix-run/router') return 'router'

          // These overlays are already used in the signed-in shell. Leave other Radix
          // primitives with their consumers so a label in sign-in can't pull in the overlays.
          if (pkg === '@radix-ui/react-dialog' || pkg === '@radix-ui/react-popover' || pkg === '@radix-ui/react-tooltip'
            || pkg === '@radix-ui/react-popper' || pkg?.startsWith('@floating-ui/')) return 'overlays'
        },
      },
    },
  },
  server: {
    port: 5173,
    proxy: { '/api': { target: process.env.AMMAN_API || 'http://127.0.0.1:8047', changeOrigin: true } },
  },
})
