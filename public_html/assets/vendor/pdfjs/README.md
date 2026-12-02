# pdf.js (vendored, hash-pinned)

Source: pdfjs-dist@6.5.438 (https://github.com/mozilla/pdf.js), Apache-2.0.
Package: https://registry.npmjs.org/pdfjs-dist/-/pdfjs-dist-6.5.438.tgz
  sha512-vg8Pw1x+AFKy4AMDvhuWl5cOYV8d698UoEANoFFhc79hqXDnZQqnOXoxw3HG907WHOg1JYOvLhP756boddFxpA==

Draws a PDF's pages in the browser. Loaded only by assets/js/joinery-pdf-pages.js,
which is the one script that names these files; a page uses that script.
No CDN, no runtime npm. Every file is a byte-for-byte copy from the package.

Kept, with the package's path in brackets:
  pdf.min.mjs, pdf.worker.min.mjs   the display script and its worker (build/)
  cmaps/                            character maps for CJK text (cmaps/)
  standard_fonts/                   stand-ins for the 14 standard fonts (standard_fonts/)
  wasm/                             JBIG2 and JPEG 2000 image decoders and the colour
                                    engine, each with its JavaScript fallback where
                                    the package has one (wasm/)
  iccs/                             the CMYK colour profile (iccs/)
  LICENSE and each folder's own licences

Left out on purpose:
  build/pdf.sandbox.*, wasm/quickjs-eval.*   run JavaScript found inside a PDF.
                                             No PDF's script is ever run here.
  build/pdf.renderer.*                       an optional second worker for drawing;
                                             joinery-pdf-pages.js never names it.
  web/                                       the ready-made viewer.
  image_decoders/, legacy/, types/, *.map, the unminified builds.

Neither script uses eval or new Function, so both run under the site's page
policy and its strict script policy. The decoders are WebAssembly, which the
policy allows ('wasm-unsafe-eval'); the worker is a file of the site's own
(worker-src 'self').

SHA-256 pins (verify before trusting):
  pdf.min.mjs                        3a88402882cfa3e7e72c2c9b5149f52f0f88baf1c5b62aa11a41abdbc2072440
  pdf.worker.min.mjs                 1e64c8240e54735ec5913b37acd5134747799cb8c6bb3777c70adbc01232d2aa
  wasm/jbig2.wasm                    466f45c2a61a698152fb5400c27e56ff2ceb73dcb71fde3fc366a502308eaab0
  wasm/jbig2_nowasm_fallback.js      70150223396487e1ccfef7eac61fc780074ad7fcc9e843b702a8a3bc23107494
  wasm/openjpeg.wasm                 7ea4b2b04613370ad4e9c1162da750cc88b4b176eac0d0c164b3caff23fc0a46
  wasm/openjpeg_nowasm_fallback.js   2855f1590e7fd7abbbf204cd13a5c09d30c92fe2c9313fb72b64aa763fe8b4f3
  wasm/qcms_bg.wasm                  663d86126d5f5fcb1c61490f94353e2a8375660b8c5498ab3ebab5a34b08800e
  iccs/CGATS001Compat-v2-micro.icc   73e1ba37d2bad5bab2a964f40a9eed96209666efc067c3322626214bbef234a0
  cmaps/ (169 files, see below)      05cf5d01311ad583432f3a6640093310b29b36cdb1557e8a4aa6cab4059cc5eb
  standard_fonts/ (16 files)         8eea4ddc69618fad235ccc9898c41a53e1e29077b4277d84a781aa567642d447

A folder's pin is the SHA-256 of its own listing:
  cd FOLDER && find . -type f | LC_ALL=C sort | xargs sha256sum | sha256sum

Upgrade: take the new package, copy the same files, update the version here
and PDFJS_VERSION in assets/js/joinery-pdf-pages.js, update the pins, and
draw a PDF in a browser on a site with the strict script policy enforced.
