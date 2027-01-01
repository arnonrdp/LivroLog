import { quasar, transformAssetUrls } from '@quasar/vite-plugin'
import vue from '@vitejs/plugin-vue'
import { fileURLToPath, URL } from 'node:url'
import { defineConfig, loadEnv } from 'vite'
import { createHtmlPlugin } from 'vite-plugin-html'
import { VitePWA } from 'vite-plugin-pwa'
import { viteStaticCopy } from 'vite-plugin-static-copy'
import vueDevTools from 'vite-plugin-vue-devtools'

// https://vitejs.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')

  return {
    build: {
      sourcemap: false, // Disable source maps to avoid eval() usage
      rollupOptions: {
        output: {
          manualChunks(id) {
            const chunks = ['axios', 'fsevents', 'lodash', 'pinia', 'quasar', 'typescript', 'vue', 'vue-i18n', 'vue-router']
            if (id.includes('/node_modules/')) {
              for (const chunkName of chunks) {
                if (id.includes(chunkName)) {
                  return chunkName
                }
              }
            } else if (id.includes('/src/stores/')) {
              return 'stores'
            } else if (id.includes('/src/wrappers/')) {
              return 'wrappers'
            }
          }
        }
      }
    },

    // Configure development options to avoid eval()
    define: {
      __VUE_PROD_DEVTOOLS__: false,
      __VUE_OPTIONS_API__: true,
      __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: false
    },

    plugins: [
      vue({
        template: { transformAssetUrls }
      }),

      quasar({
        sassVariables: fileURLToPath(new URL('./src/quasar-variables.sass', import.meta.url))
      }),

      createHtmlPlugin({
        inject: {
          data: {
            VITE_API_URL: env.VITE_API_URL || 'http://localhost:8000',
            VITE_FRONTEND_URL: env.VITE_FRONTEND_URL || 'https://livrolog.com'
          }
        }
      }),

      vueDevTools(),

      // Copy OG wood textures to stable paths (avoid hashed filenames)
      // Use the new smaller shelf textures under src/assets/textures
      viteStaticCopy({
        // vite-plugin-static-copy v4 always preserves the source dir structure; stripBase flattens it back
        targets: [
          { src: 'src/assets/textures/shelfleft.jpg', dest: 'og/textures', rename: { stripBase: true } },
          { src: 'src/assets/textures/shelfright.jpg', dest: 'og/textures', rename: { stripBase: true } },
          { src: 'src/assets/textures/shelfcenter.jpg', dest: 'og/textures', rename: { stripBase: true } }
        ]
      }),

      VitePWA({
        registerType: 'autoUpdate',
        manifest: false,
        workbox: {
          // Hashed files are never fetched again under the same cache: a new id makes every browser fetch all of them,
          // for those that kept index.html in the place of a script during the deploy of 2027-01-01
          cacheId: 'livrolog-2',
          cleanupOutdatedCaches: true,
          globPatterns: ['**/*.{js,css,svg,png,jpg,jpeg,webp,woff,woff2}'],
          runtimeCaching: [
            // API endpoints caching - NetworkFirst strategy for fresh data with fallback
            {
              urlPattern: /^\/api\//,
              handler: 'NetworkFirst',
              options: {
                cacheName: 'api-cache',
                networkTimeoutSeconds: 5,
                expiration: {
                  maxEntries: 50,
                  maxAgeSeconds: 60 * 60 * 24 // 1 day
                }
              }
            },
            // Static assets caching - StaleWhileRevalidate for quick load with background updates
            {
              urlPattern: /\.(png|jpg|jpeg|svg|gif|webp)$/,
              handler: 'StaleWhileRevalidate',
              options: {
                cacheName: 'img-cache',
                expiration: {
                  maxEntries: 60,
                  maxAgeSeconds: 60 * 60 * 24 * 7 // 7 days
                }
              }
            },
            // Book covers from Google Books API - CacheFirst for instant loading
            {
              urlPattern: /https:\/\/.*(googleapis\.com|googleusercontent\.com).*\.(jpg|jpeg|png|webp)/,
              handler: 'CacheFirst',
              options: {
                cacheName: 'book-covers-cache',
                expiration: {
                  maxEntries: 100,
                  maxAgeSeconds: 60 * 60 * 24 * 30 // 30 days
                },
                cacheableResponse: {
                  statuses: [0, 200]
                }
              }
            }
          ]
        }
      })
    ],

    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url))
      }
    },

    server: {
      headers: {
        'Cross-Origin-Opener-Policy': 'same-origin-allow-popups',
        'Cross-Origin-Embedder-Policy': 'unsafe-none'
      }
    }
  }
})
