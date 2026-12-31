import { beforeEach, describe, expect, it, vi } from 'vitest'
import { trackShelfSize } from '../trackShelfSize'

describe('trackShelfSize', () => {
  beforeEach(() => {
    window.gtag = vi.fn()
  })

  it.each([
    [5, 1, true],
    [40, 38, true],
    [4, 1, false],
    [6, 1, false],
    [40, 3, false],
    // Already on the shelf: the API sends no count
    [undefined as unknown as number, 1, false]
  ])('%s books after adding %s: %s', (total, added, sent) => {
    trackShelfSize(total, added)
    expect(window.gtag).toHaveBeenCalledTimes(sent ? 1 : 0)
  })
})
