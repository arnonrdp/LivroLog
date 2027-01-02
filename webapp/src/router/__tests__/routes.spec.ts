import { describe, expect, it } from 'vitest'
import router from '../index'

describe('routes', () => {
  it('keeps the pages with a name of their own out of the username space', () => {
    expect(router.resolve('/skoob').name).toBe('skoob')
    expect(router.resolve('/livros-do-momento').name).toBe('moment')
    expect(router.resolve('/arnon').name).toBe('person')
  })
})
