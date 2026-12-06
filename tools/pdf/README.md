# Native PDF fonts

The runtime uses the locked native `tecnickcom/tc-lib-pdf 8.90.1`, without the TCPDF facade. Commit `library/PdfFonts` together with the renderer and Composer lock. Its generated JSON/CTG/z assets contain the unchanged eight existing FreeSans/DejaVuSans TTF programs and fourteen standard core faces. No font download, conversion, Composer script or write to this directory occurs during HTTP rendering.

`sources.json` under `font-sources` records the original source hashes, TTF program hashes and the pinned official core mirror. Source notices and their original FreeFont GPL/font exceptions, DejaVu/Bitstream notices and core mirror LGPL notice are retained there and copied to the generated `licenses` directory. The deployed assets must retain these notices.

With the locked dependencies installed using `composer install --no-dev --no-scripts --no-plugins`, rebuild offline into a **new** directory:

```sh
php tools/pdf/build-fonts.php /tmp/dewawi-font-build
```

Compare every generated file and `sources.json` with `library/PdfFonts`; the PHP 8.2 and 8.3 builds are byte-identical. The builder verifies all source hashes before importing, uses a private temporary source subdirectory, removes it in `finally`, and never accesses the network. Do not overwrite the runtime directory during requests. The committed output can be deployed directly; regeneration is an explicit build operation only.

See [PDF migration and operating instructions](../../docs/pdf-engine-compatibility.md).
