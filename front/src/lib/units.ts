/** Natural comparison (2 before 10 before 101), the way unit and building names are read. */
const collator = new Intl.Collator('ar', { numeric: true, sensitivity: 'base' })

export const naturalCompare = (a: string, b: string): number => collator.compare(a, b)

/**
 * Comparator for a unit column: building name first, then the unit number, both in natural
 * order. A row without a unit (e.g. a building-level reservation) sorts last.
 */
export function byUnit<T>(
  unit: (row: T) => string | null | undefined,
  building?: (row: T) => string | null | undefined,
): (a: T, b: T) => number {
  return (a, b) => {
    const ua = (unit(a) ?? '').trim()
    const ub = (unit(b) ?? '').trim()
    if (!ua || !ub) return ua === ub ? 0 : ua ? -1 : 1
    if (building) {
      const ba = (building(a) ?? '').trim()
      const bb = (building(b) ?? '').trim()
      const c = naturalCompare(ba, bb)
      if (c) return c
    }
    return naturalCompare(ua, ub)
  }
}
