import type { ReadingStatus } from './Book'

export interface GoodReadsImport {
  id: number
  total: number
  processed: number
  imported: number
  skipped: number
  failed: number
  failed_titles: string[] | null // '#12' is a line without a title
  waiting: number // to look for again in a few minutes or, when paused, tomorrow
  paused: boolean // out of Google's queries for the day
  reading_status: ReadingStatus | null // of a pasted list
  active: boolean
}
