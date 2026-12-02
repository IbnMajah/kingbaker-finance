export function splitShortage(amount, count) {
  const safeCount = Math.max(1, Number(count) || 1)
  const cents = Math.round(Number(amount || 0) * 100)
  const sign = cents < 0 ? -1 : 1
  const absolute = Math.abs(cents)
  const base = Math.floor(absolute / safeCount)
  const remainder = absolute % safeCount

  return Array.from({ length: safeCount }, (_, index) => {
    const share = base + (index < remainder ? 1 : 0)

    return (sign * share) / 100
  })
}
