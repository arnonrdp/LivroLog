import { describe, expect, it } from 'vitest'
import router from '../index'

describe('routes', () => {
  it('keeps /skoob out of the username space', () => {
    expect(router.resolve('/skoob').name).toBe('skoob')
    expect(router.resolve('/arnon').name).toBe('person')
  })
})
