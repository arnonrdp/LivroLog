/**
 * Loads the barcode reader, only when somebody opens the camera: it weighs about 1 MB.
 * Safari has no reader of its own, so every browser uses this one.
 *
 * @returns Gives the ISBN in a picture, or null. Other barcodes, as a shop's price tag, are not books.
 */
export function loadIsbnReader(): Promise<(image: ImageData) => Promise<string | null>> {
  return Promise.all([import('zxing-wasm/reader'), import('zxing-wasm/reader/zxing_reader.wasm?url')]).then(([zxing, wasm]) => {
    // From our own site: by default the library gets this file from a CDN
    zxing.prepareZXingModule({ overrides: { locateFile: () => wasm.default } })

    return (image) =>
      zxing
        .readBarcodes(image, { formats: ['EAN13'] })
        .then((results) => results.map((result) => result.text).find((text) => /^97[89]/.test(text)) ?? null)
  })
}
