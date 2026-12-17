# Rendering lists

From a source checkout with Composer dependencies installed, run both commands with the same PHP binary.

```sh
php -d opcache.enable_cli=0 bench/render.php
php -d opcache.enable_cli=1 bench/render.php
```

Check that `opcache` changes from `false` to `true` and that `output_sha256` stays identical. The second
command requires OPcache to be installed and enabled. When active, the script checks that PHP cached
every fixture. Immediately after checkout, file update protection can delay caching for a few seconds.

Each process warms up all four strategies once, then rotates their order over 20 measured rounds.
Each round changes the data and compares the HTML byte for byte. Timings cover only the page render,
including its layout, 50 calls to the same section template and 500 rows. Data generation, verification
and process startup are outside the timer. Repeat both commands to assess local variation.

See [the loop guide](../docs/includes-and-loops.md#how-opcache-affects-rendering) for example results.
This smaller version of [template-cost](https://github.com/lekoala/heavy-world-experiment/tree/main/experiments/template-cost)
reuses a section template per strategy instead of generating 50 distinct files. To measure engine changes,
run this same benchmark against both revisions. The validation optimization applies to all four strategies.
