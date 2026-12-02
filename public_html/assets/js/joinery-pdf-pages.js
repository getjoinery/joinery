/**
 * joinery-pdf-pages.js - draw a PDF's pages into canvases.
 *
 * The one script that names the vendored pdf.js (assets/vendor/pdfjs). A page
 * loads this file and calls:
 *
 *   JoineryPdfPages.open(source)            source: a URL, or the bytes
 *     .then(function (doc) {
 *       doc.count                           how many pages
 *       doc.sizes()                         -> Promise of [{width, height}, ...]
 *                                           in points, as displayed
 *       var view = doc.mount(container, {
 *         sizes: [...],                     optional: the sizes, when the page
 *                                           already knows them (saves a pass)
 *         onPage: function (el, number, size) {}   called once per page, when
 *                                           its box is in the document
 *       });                                 -> Promise of a view
 *       view.redraw()                       after the container changed width
 *       view.destroy()
 *       doc.text(maxChars)                  -> Promise of {text, truncated}: the
 *                                           words, page after page
 *       doc.destroy()
 *     });
 *
 * mount() puts one box per page in the container, each the container's width
 * and the page's shape:
 *
 *   <div class="jy-pdf-page" data-page="3" style="position:relative; aspect-ratio: 612 / 792">
 *     <canvas></canvas>
 *   </div>
 *
 * The box is positioned, so a caller lays its own things over a page by
 * percentages of the box and they stay put at any width.
 *
 * Pages are drawn as they come near the screen, two at a time, and a page far
 * from the screen gives its canvas back, so a file of hundreds of pages does
 * not hold hundreds of bitmaps (a phone refuses long before that).
 *
 * Only pictures of pages are drawn: no text layer, no links, no form fields,
 * and no script inside a PDF is ever run (the files that would run one are
 * not shipped).
 *
 * pdf.js is a module; this file is a plain script that imports it on first
 * use, so a page that never opens a PDF never fetches it.
 *
 * @version 1.1.0 - doc.text(): the words of the PDF as plain text
 * @version 1.0.0
 */
(function () {
	'use strict';

	var PDFJS_VERSION = '6.5.438';
	/** How many drawn pages are kept; the ones farthest from the screen go first. */
	var KEEP_DRAWN = 12;
	/** How many pages are drawn at once. */
	var DRAW_AT_ONCE = 2;
	/** The most pixels one page's canvas may have (a phone's limit is near 16 million). */
	var MAX_CANVAS_PIXELS = 8000000;

	// /assets/js/joinery-pdf-pages.js -> /assets/vendor/pdfjs/
	var own = document.currentScript && document.currentScript.src ? document.currentScript.src : '';
	var base = own ? new URL('../vendor/pdfjs/', own).href : '/assets/vendor/pdfjs/';
	var stamp = '?v=' + PDFJS_VERSION;

	var library = null;
	function load() {
		if (!library) {
			library = import(base + 'pdf.min.mjs' + stamp).then(function (lib) {
				lib.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.mjs' + stamp;
				return lib;
			});
			library.catch(function () { library = null; });
		}
		return library;
	}

	function bytesOf(source) {
		if (typeof source === 'string') {
			return fetch(source, { credentials: 'same-origin' }).then(function (response) {
				if (!response.ok) {
					throw new Error('The PDF could not be fetched (' + response.status + ').');
				}
				return response.arrayBuffer();
			}).then(function (buffer) { return new Uint8Array(buffer); });
		}
		if (source instanceof ArrayBuffer) {
			return Promise.resolve(new Uint8Array(source));
		}
		if (source instanceof Uint8Array) {
			// pdf.js hands its bytes to the worker; the caller keeps its own.
			return Promise.resolve(new Uint8Array(source));
		}
		return Promise.reject(new Error('A PDF is opened from a URL or from bytes.'));
	}

	function sizeOf(page) {
		var viewport = page.getViewport({ scale: 1 });
		return { width: Math.round(viewport.width * 100) / 100, height: Math.round(viewport.height * 100) / 100 };
	}

	function open(source) {
		return Promise.all([load(), bytesOf(source)]).then(function (got) {
			var lib = got[0];
			var task = lib.getDocument({
				data: got[1],
				cMapUrl: base + 'cmaps/',
				cMapPacked: true,
				standardFontDataUrl: base + 'standard_fonts/',
				wasmUrl: base + 'wasm/',
				iccUrl: base + 'iccs/',
				enableXfa: false,
				disableWorkerRendering: true
			});
			return task.promise.then(function (pdf) {
				return makeDoc(lib, task, pdf);
			});
		});
	}

	function makeDoc(lib, task, pdf) {
		var views = [];
		var known = null;

		function sizes() {
			if (!known) {
				var list = [];
				var chain = Promise.resolve();
				for (var n = 1; n <= pdf.numPages; n++) {
					(function (number) {
						chain = chain.then(function () {
							return pdf.getPage(number).then(function (page) {
								list.push(sizeOf(page));
							});
						});
					})(n);
				}
				known = chain.then(function () { return list; });
				known.catch(function () { known = null; });
			}
			return known;
		}

		function mount(container, options) {
			options = options || {};
			var given = Array.isArray(options.sizes) && options.sizes.length === pdf.numPages
				? Promise.resolve(options.sizes) : sizes();
			return given.then(function (list) {
				var view = makeView(lib, pdf, container, list, options);
				views.push(view);
				return view;
			});
		}

		function destroy() {
			views.splice(0).forEach(function (view) { view.destroy(); });
			return task.destroy();
		}

		/**
		 * The words of the PDF, page after page, as plain text: a promise of
		 * {text, truncated}. Stops once maxChars are read (default 200000).
		 * A scanned PDF has no words to give and answers ''.
		 */
		function text(maxChars) {
			var limit = maxChars > 0 ? maxChars : 200000;
			var out = '';
			var number = 0;
			function next() {
				if (number >= pdf.numPages || out.length >= limit) {
					return Promise.resolve();
				}
				number++;
				return pdf.getPage(number).then(function (page) {
					return page.getTextContent();
				}).then(function (content) {
					var line = '';
					content.items.forEach(function (item) {
						if (typeof item.str !== 'string') {
							return;
						}
						line += item.str;
						if (item.hasEOL) {
							line += '\n';
						}
					});
					out += (out ? '\n\n' : '') + line.replace(/[ \t]+\n/g, '\n').trim();
					return next();
				});
			}
			return next().then(function () {
				var truncated = out.length > limit || (out.length >= limit && number < pdf.numPages);
				return { text: out.slice(0, limit), truncated: truncated };
			});
		}

		return { count: pdf.numPages, sizes: sizes, mount: mount, text: text, destroy: destroy };
	}

	function makeView(lib, pdf, container, sizes, options) {
		var boxes = [];
		var near = {};      // page number -> true while it is near the screen
		var drawn = [];     // page numbers holding a bitmap, oldest first
		var waiting = [];   // page numbers to draw
		var running = {};   // page number -> render task
		var busy = 0;
		var gone = false;

		sizes.forEach(function (size, index) {
			var box = document.createElement('div');
			box.className = 'jy-pdf-page';
			box.setAttribute('data-page', String(index + 1));
			box.style.position = 'relative';
			box.style.width = '100%';
			box.style.aspectRatio = size.width + ' / ' + size.height;
			var canvas = document.createElement('canvas');
			canvas.style.display = 'block';
			canvas.style.width = '100%';
			canvas.style.height = '100%';
			canvas.width = 0;
			canvas.height = 0;
			box.appendChild(canvas);
			container.appendChild(box);
			boxes.push({ box: box, canvas: canvas, size: size, at: 0 });
			if (typeof options.onPage === 'function') {
				options.onPage(box, index + 1, size);
			}
		});

		var watcher = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				var number = Number(entry.target.getAttribute('data-page'));
				if (entry.isIntersecting) {
					near[number] = true;
					want(number);
				} else {
					delete near[number];
				}
			});
		}, { rootMargin: '150% 0px 150% 0px' });
		boxes.forEach(function (one) { watcher.observe(one.box); });

		function want(number) {
			var one = boxes[number - 1];
			var width = Math.round(one.box.clientWidth);
			if (gone || !width || one.at === width || running[number] || waiting.indexOf(number) !== -1) {
				return;
			}
			waiting.push(number);
			pump();
		}

		function pump() {
			while (!gone && busy < DRAW_AT_ONCE && waiting.length) {
				var number = waiting.shift();
				if (near[number]) {
					draw(number);
				}
			}
		}

		function draw(number) {
			var one = boxes[number - 1];
			var width = Math.round(one.box.clientWidth);
			busy++;
			pdf.getPage(number).then(function (page) {
				var ratio = window.devicePixelRatio || 1;
				var scale = (width / one.size.width) * ratio;
				var pixels = one.size.width * scale * one.size.height * scale;
				if (pixels > MAX_CANVAS_PIXELS) {
					scale = scale * Math.sqrt(MAX_CANVAS_PIXELS / pixels);
				}
				var viewport = page.getViewport({ scale: scale });
				// Drawn off the page and swapped in whole, so a redraw never
				// shows a blank or half-painted page.
				var fresh = document.createElement('canvas');
				fresh.width = Math.floor(viewport.width);
				fresh.height = Math.floor(viewport.height);
				var task = page.render({ canvas: fresh, viewport: viewport, annotationMode: lib.AnnotationMode.DISABLE });
				running[number] = task;
				return task.promise.then(function () {
					if (gone) {
						return;
					}
					one.canvas.width = fresh.width;
					one.canvas.height = fresh.height;
					one.canvas.getContext('2d').drawImage(fresh, 0, 0);
					one.at = width;
					fresh.width = 0;
					fresh.height = 0;
					remember(number);
				});
			}).catch(function (error) {
				if (!error || error.name !== 'RenderingCancelledException') {
					one.box.setAttribute('data-error', '1');
				}
			}).then(function () {
				delete running[number];
				busy--;
				pump();
			});
		}

		function remember(number) {
			var had = drawn.indexOf(number);
			if (had !== -1) {
				drawn.splice(had, 1);
			}
			drawn.push(number);
			for (var i = 0; drawn.length > KEEP_DRAWN && i < drawn.length;) {
				if (near[drawn[i]]) {
					i++;
					continue;
				}
				var old = boxes[drawn[i] - 1];
				old.canvas.width = 0;
				old.canvas.height = 0;
				old.at = 0;
				drawn.splice(i, 1);
			}
		}

		function redraw() {
			Object.keys(near).forEach(function (number) { want(Number(number)); });
		}

		function destroy() {
			if (gone) {
				return;
			}
			gone = true;
			watcher.disconnect();
			Object.keys(running).forEach(function (number) { running[number].cancel(); });
			boxes.forEach(function (one) {
				one.canvas.width = 0;
				one.canvas.height = 0;
				if (one.box.parentNode) {
					one.box.parentNode.removeChild(one.box);
				}
			});
		}

		return { redraw: redraw, destroy: destroy };
	}

	window.JoineryPdfPages = { open: open, version: PDFJS_VERSION };
})();
