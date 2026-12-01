import { describe, it, expect } from 'vitest'
import { binIndex, describeChange, describePercentile, describeRainNow, monthName, percentileBand, shares } from '@/utilities/gaugeStats'

describe('gaugeStats', () => {
  it('quotes the larger side of a percentile', () => {
    expect(describePercentile(72.4)).toBe('Higher than 72% of readings')
    expect(describePercentile(20)).toBe('Lower than 80% of readings')
    expect(describePercentile(85, { kind: 'rain', noun: 'days' })).toBe('Wetter than 85% of days')
    expect(describePercentile(10, { kind: 'rain', noun: 'December days' })).toBe('Drier than 90% of December days')
    expect(describePercentile(99.7)).toBe('Higher than 99% of readings')
    expect(describePercentile(100)).toBe('Higher than all readings')
    expect(describePercentile(0, { kind: 'rain', noun: 'weeks' })).toBe('Drier than all weeks')
    expect(describePercentile(null)).toBeNull()
  })

  it('bands percentiles into words', () => {
    expect(percentileBand(5).label).toBe('Unusually low')
    expect(percentileBand(20).label).toBe('Lower than usual')
    expect(percentileBand(50).label).toBe('Typical')
    expect(percentileBand(80).label).toBe('Higher than usual')
    expect(percentileBand(95).label).toBe('Unusually high')
    expect(percentileBand(95, 'rain').label).toBe('Unusually wet')
    expect(percentileBand(undefined)).toBeNull()
  })

  it('finds the bin holding a value, clamping outliers to the end bins', () => {
    const edges = [0, 1, 2, 3, 4]
    expect(binIndex(0.5, edges)).toBe(0)
    expect(binIndex(2, edges)).toBe(2)
    expect(binIndex(-3, edges)).toBe(0)
    expect(binIndex(10, edges)).toBe(3)
    expect(binIndex(4, edges)).toBe(3)
    expect(binIndex(null, edges)).toBe(-1)
  })

  it('turns counts into percentage shares', () => {
    expect(shares([1, 3])).toEqual([25, 75])
    expect(shares([0, 0])).toEqual([0, 0])
  })

  it('describes the change in level over the trend window', () => {
    expect(describeChange(0.032, 60)).toBe('+3 cm in the last hour')
    expect(describeChange(-0.004, 45)).toBe('−4 mm in the last 45 min')
    expect(describeChange(0.0, 60)).toBe('no change in the last hour')
    expect(describeChange(-0.12, 120)).toBe('−12 cm in the last 2 hours')
    expect(describeChange(null, 60)).toBeNull()
  })

  it('describes what the rain is doing now', () => {
    expect(describeRainNow({ last_hour_mm: 2, previous_hour_mm: 0.4, hours_since_rain: 0 }).label).toBe('Raining, getting heavier')
    expect(describeRainNow({ last_hour_mm: 0.2, previous_hour_mm: 1.2, hours_since_rain: 0 }).label).toBe('Raining, easing off')
    expect(describeRainNow({ last_hour_mm: 1, previous_hour_mm: 1, hours_since_rain: 0 }).label).toBe('Raining steadily')
    expect(describeRainNow({ last_hour_mm: 0, previous_hour_mm: 0, hours_since_rain: 5.4 }).label).toBe('Dry for 5 h')
    expect(describeRainNow({ last_hour_mm: 0, previous_hour_mm: 0, hours_since_rain: 72 }).label).toBe('Dry for 3 days')
    expect(describeRainNow({ last_hour_mm: 0, previous_hour_mm: 0, hours_since_rain: null }).label).toBe('No rain in the last week')
  })

  it('names months', () => {
    expect(monthName(12)).toBe('December')
  })
})
