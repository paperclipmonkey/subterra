// Helpers for putting a live river level or rainfall reading in the context of
// its gauge's long-run distribution (see GaugeStatisticsService on the API).

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']

export const monthName = month => MONTHS[(month || 1) - 1]

/**
 * How unusual a percentile is, as a word and a colour. Rain is skewed (most
 * days are dry), so it gets its own words.
 */
export const percentileBand = (percentile, kind = 'level') => {
  if (percentile === null || percentile === undefined) return null
  const words = kind === 'rain'
    ? ['Unusually dry', 'Drier than usual', 'Typical', 'Wetter than usual', 'Unusually wet']
    : ['Unusually low', 'Lower than usual', 'Typical', 'Higher than usual', 'Unusually high']
  const colors = ['orange', 'amber', 'success', 'deep-orange', 'red']
  const i = percentile < 10 ? 0 : percentile < 25 ? 1 : percentile <= 75 ? 2 : percentile <= 90 ? 3 : 4
  return { label: words[i], color: colors[i] }
}

/**
 * "Higher than 72% of readings" / "Lower than 80% of readings", or for rain
 * "Wetter than 85% of days". Always quotes the larger side so it reads naturally.
 */
export const describePercentile = (percentile, { kind = 'level', noun = 'readings' } = {}) => {
  if (percentile === null || percentile === undefined) return null
  const [up, down] = kind === 'rain' ? ['Wetter', 'Drier'] : ['Higher', 'Lower']
  // Beyond everything on record says so, rather than "higher than 100%".
  if (percentile >= 100) return `${up} than all ${noun}`
  if (percentile <= 0) return `${down} than all ${noun}`
  // Otherwise never round up to "100%", which would overstate it.
  const p = Math.round(percentile)
  if (p >= 50) return `${up} than ${Math.min(p, 99)}% of ${noun}`
  return `${down} than ${Math.min(100 - p, 99)}% of ${noun}`
}

/** Index of the histogram bin holding a value; outliers fall in the end bins. */
export const binIndex = (value, edges) => {
  const bins = edges.length - 1
  if (value === null || value === undefined || bins < 1) return -1
  const width = (edges[bins] - edges[0]) / bins
  return Math.max(0, Math.min(bins - 1, Math.floor((value - edges[0]) / width)))
}

/** Shares of a histogram as percentages, so all-year and one-month counts compare. */
export const shares = counts => {
  const total = (counts || []).reduce((a, b) => a + b, 0)
  return (counts || []).map(c => (total ? (c / total) * 100 : 0))
}

/** "+3 cm in the last hour", "−12 mm in the last 45 min", "no change in the last hour". */
export const describeChange = (change, minutes) => {
  if (change === null || change === undefined || !minutes) return null
  const window = minutes >= 55 && minutes <= 65
    ? 'the last hour'
    : minutes % 60 === 0 ? `the last ${minutes / 60} hours` : `the last ${minutes} min`
  const abs = Math.abs(change)
  if (abs < 0.0005) return `no change in ${window}`
  const sign = change > 0 ? '+' : '−'
  const amount = abs >= 0.01 ? `${Math.round(abs * 100)} cm` : `${Math.round(abs * 1000)} mm`
  return `${sign}${amount} in ${window}`
}

/** What the rain is doing now, from the gauge's recent totals. */
export const describeRainNow = totals => {
  if (!totals) return null
  const { last_hour_mm: hour, previous_hour_mm: previous, hours_since_rain: since } = totals
  if (hour > 0) {
    if (hour > previous * 1.5) return { label: 'Raining, getting heavier', trend: 'Rising' }
    if (hour < previous / 1.5) return { label: 'Raining, easing off', trend: 'Falling' }
    return { label: 'Raining steadily', trend: 'Steady' }
  }
  if (since === null || since === undefined) return { label: 'No rain in the last week', trend: 'Steady' }
  if (since < 1) return { label: 'Just stopped', trend: 'Falling' }
  if (since < 48) return { label: `Dry for ${Math.round(since)} h`, trend: 'Steady' }
  return { label: `Dry for ${Math.round(since / 24)} days`, trend: 'Steady' }
}
