# QR reader for browsers without one

Third-party files, copied unmodified. They are loaded only by
`assets/js/admin-loyalty.js` (wp-admin → Haramara → Tarjetas y avisos), only
when someone taps «Escanear tarjeta», and only in a browser that has no
built-in `BarcodeDetector` for QR codes (Safari, Firefox, Chrome on Windows).
Nothing is fetched from a CDN: the script is pointed at the `.wasm` file here.

| File | From | Version | Licence |
| --- | --- | --- | --- |
| `barcode-detector.js` | npm `barcode-detector`, `dist/iife/ponyfill.js` | 3.2.1 | MIT |
| `zxing_reader.wasm` | npm `zxing-wasm`, `dist/reader/zxing_reader.wasm` | 3.1.1 | MIT; built from zxing-cpp (Apache-2.0), commit `6c2961d2a9ea4bc4e4ae8f37b1497299f04dd861` |

Both packages are already in this repository's `package-lock.json` (the POS
app's web camera uses them through `expo-camera`). **Update the two files
together**: the script expects the `.wasm` of the `zxing-wasm` version it was
built against.

```
cp node_modules/barcode-detector/dist/iife/ponyfill.js   barcode-detector.js
cp node_modules/zxing-wasm/dist/reader/zxing_reader.wasm zxing_reader.wasm
```

## Licences

barcode-detector and zxing-wasm:

> MIT License
>
> Copyright (c) 2023 Ze-Zheng Wu
>
> Permission is hereby granted, free of charge, to any person obtaining a copy
> of this software and associated documentation files (the "Software"), to deal
> in the Software without restriction, including without limitation the rights
> to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
> copies of the Software, and to permit persons to whom the Software is
> furnished to do so, subject to the following conditions:
>
> The above copyright notice and this permission notice shall be included in all
> copies or substantial portions of the Software.
>
> THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
> IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
> FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
> AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
> LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
> OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
> SOFTWARE.

zxing-cpp (compiled into `zxing_reader.wasm`): Apache License 2.0,
<https://github.com/zxing-cpp/zxing-cpp/blob/master/LICENSE>.
