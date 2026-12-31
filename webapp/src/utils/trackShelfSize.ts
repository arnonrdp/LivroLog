/**
 * Report to GA4 that a shelf has just reached 5 books, the point where we call an account active.
 *
 * @param total books on the shelf now
 * @param added how many of them came in this step (an import adds many at once)
 */
export function trackShelfSize(total: number, added = 1): void {
  if (total >= 5 && total - added < 5) window.gtag?.('event', 'shelf_5_books')
}
