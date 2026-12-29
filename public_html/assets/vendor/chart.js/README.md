# Chart.js (vendored, hash-pinned)

Source: chart.js@4.6.4 (https://github.com/chartjs/Chart.js), MIT.
Bundles: @kurkle/color@0.6.6, MIT.
Package: https://registry.npmjs.org/chart.js/-/chart.js-4.6.4.tgz
  sha512-gY/VvLgTTN1lLn3CPDjkaNp3SGj8rYbE0mQy3DAGJO4Gi8wyRz3045j8srUntjZpJCwErHBJ/bww1X9OGnZdAQ==
File: chart.umd.min.js, a byte-for-byte copy from the package (dist/). One
self-contained script that sets `window.Chart`. No CDN, no runtime npm.

Draws the line charts of the analytics admin pages. A page names this file and
assets/js/admin-analytics.js, which makes a chart of each
`<canvas data-jy-chart="...">`.

SHA-256 pin (verify before trusting):
  chart.umd.min.js  372b48e7d4d88925b6209150e6089664f6fa8665bddf265d9996498c4d9f1f2f

An upgrade: copy the file and LICENSE.md from the new package, change the
versions and both sums here, and look at /admin/admin_analytics_stats and
/admin/admin_analytics_attribution in a browser.
