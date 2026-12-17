# Stockfish engine files

These two files are served unmodified:

- `stockfish-19-lite-single.js`: SHA-256 `ccb130d7ff29408531c47d859a49f91d59d4f482d05a53eb1a3231a4f624c91a`
- `stockfish-19-lite-single.wasm`: SHA-256 `ee4f115bdb2d32cadf96cada104a05b5ec257d7ad6f57582190b49bc71f096de`

Upstream package: `stockfish` 19.0.1 on npm (`npm pack stockfish@19.0.1`, tarball SHA-256
`c3695e2a3afbc61c6439c689cb8b95cec4627bcda407193f6b7c3a5702fac839`), files `bin/stockfish-19-lite-single.js` and
`bin/stockfish-19-lite-single.wasm`.

Source code of the build: https://github.com/nmrugg/stockfish.js (WebAssembly port of Stockfish 19).
Source code of Stockfish: https://github.com/official-stockfish/Stockfish

Licence: GNU General Public License version 3, full text in `COPYING.txt`. The page talks to the engine only
through UCI text messages posted to a separately served worker; the engine is a separate program and is not
combined with the site's own scripts.
