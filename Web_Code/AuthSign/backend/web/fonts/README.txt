Fonts of the AuthSign dashboard (self-hosted; the CSP allows font-src 'self' only)
================================================================================

All files are WOFF2, served from backend/web/fonts/ and declared in css/fonts.css.
They were taken from the woff2 files of another internal EHS portal (same organisation);
the licence of each font was read from the font's own "name" table and the matching
licence text is shipped next to it.

roboto/Roboto-{Light,Regular,Medium,Bold}.woff2
    Roboto, Version 2.000980 (2014). Name table: "Font data copyright Google 2014",
    "Licensed under the Apache License, Version 2.0", http://www.apache.org/licenses/LICENSE-2.0.
    "Roboto is a trademark of Google."  Licence text: roboto/LICENSE.txt (Apache-2.0).
    Unmodified.

almarai/Almarai-{Regular,Bold}.woff2
    Almarai, Version 1.10. Name table: "Copyright (c) 2019 by Almarai. All rights reserved.",
    licence URL http://scripts.sil.org/OFL (no licence description record).
    Licence text: almarai/OFL.txt (SIL Open Font License 1.1). Unmodified; the font is
    not sold and keeps its name, as the OFL requires.

material-symbols/MaterialSymbolsOutlined-authsign.woff2
    Material Symbols Outlined 24pt, Version 2.719, "Copyright 2020-2024 Google LLC."
    The name table carries no licence record; Google publishes Material Symbols under the
    Apache License 2.0 (github.com/google/material-design-icons). Licence text:
    material-symbols/LICENSE.txt.
    MODIFIED (Apache-2.0 section 4(b) notice): subset by the AuthSign project with
    fontTools pyftsubset to 17 glyphs addressed by code point, layout features dropped:
    U+E871 dashboard, U+E5C3 apps, U+EA25 token, U+F012 gpp_bad, U+E14B block,
    U+E574 category, U+E0DA vpn_key, U+E889 history, U+F02E manage_accounts,
    U+E9BA logout, U+E894 language, U+E5D2 menu, U+E145 add, U+E8B6 search,
    U+E002 warning, U+E7FD person, U+E5CD close.
