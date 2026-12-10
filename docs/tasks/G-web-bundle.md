# Brief G: split the large web bundle (no migration)

The production build warns that `index-*.js` is about 530 kB and `xlsx-*.js` about 430 kB after minification.
Page components are already loaded with `React.lazy` in `frontend/src/App.tsx`.

## G1. Smaller first load
- In `frontend/vite.config.ts` add `build.rollupOptions.output.manualChunks` that puts large shared libraries in
  their own long-cached chunks (for example react and react-dom, the router, the chart library, radix / UI
  primitives, date helpers). Find the real heavy modules from the imports; do not guess names that are not installed.
- `xlsx` must load only when someone imports or exports a spreadsheet: make every import of it dynamic
  (`await import('xlsx')`) at the point of use. Same for any other library used on one screen only (PDF, charts on
  one report, audio recorder, etc.).
- The sign-in page and the app shell must not pull in screen-only libraries.
- Keep behaviour identical. No new packages.

## Checks
- `npx tsc --noEmit -p tsconfig.app.json` passes.
- Claude will run `npm run build` (the sandbox may not allow it) and expects no chunk over 500 kB and no change in
  what any screen does. List in your report which libraries moved and where they now load.
