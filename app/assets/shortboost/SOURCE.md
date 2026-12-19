# shortboost upstream data

Bundled verbatim from https://github.com/ssl/shortboost (main branch):
`README.md` (character table), `representations.txt`, `combos.txt`,
`buyable-tlds.txt`.

The upstream repository publishes no LICENSE file; the bundled files are
factual Unicode mapping data (character -> representation) used here to
generate `assets/shortboost.js` and `lib/shortboost-data.php` via
`ops/build-shortboost.php`. Regenerate after updating the bundled data:

    php ops/build-shortboost.php

Generation rule: per representation, the first listed character is used,
except that a lowercase variant is preferred when one is listed (matching
the characters upstream ships, e.g. `iv` -> `ⅳ`, `ij` -> `ĳ`).
