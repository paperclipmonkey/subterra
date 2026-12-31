import { describe, it, expect } from 'vitest'
import { withoutEmptyLines } from '@/utilities/markdown'

describe('withoutEmptyLines', () => {
  it('drops the <br /> lines Milkdown saves for empty paragraphs', () => {
    expect(withoutEmptyLines('One\n\n<br />\n\nTwo\n\n<br>\n')).toBe('One\n\n\nTwo\n\n')
  })

  it('leaves other text alone, including an inline <br />', () => {
    expect(withoutEmptyLines('One <br /> two')).toBe('One <br /> two')
  })

  it('handles a missing description', () => {
    expect(withoutEmptyLines(null)).toBe('')
  })
})
