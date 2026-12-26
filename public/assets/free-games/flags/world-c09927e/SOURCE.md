# Source of the flag pictures

- Repository: https://github.com/hampusborgos/country-flags
- Commit: `c09927e63705529bbf59ca6684cd9b23225dddad`, 2026-03-10
- Files: `svg/<code>.svg`, the 200 countries of `resources/data/flags/countries.php`
- Licence: the repository has no licence file. Its README says the flags are in the public domain:

> The flags are not under copyright protection since flags are in public domain (there may be other restrictions on how the flag can be used though).

## How the files were made

1. Each source file was checked against the git blob hash of the commit above.
2. SVGO 4.1.0, `multipass: true`, `floatPrecision: 2`, `preset-default`.
3. `af.svg` alone has its paths rounded to one decimal (`convertPathData.floatPrecision: 1`), 38.6 KB instead of 62.6 KB as sent.
4. `width` and `height` were added from the `viewBox`, so that every browser reads the true shape of the flag.

A later change of the pictures goes into a new folder with the short hash of its commit, because `/assets/` is cached by its address.
