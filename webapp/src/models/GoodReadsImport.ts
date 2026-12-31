export interface GoodReadsImport {
  id: number
  total: number
  processed: number
  imported: number
  skipped: number
  failed: number
  failed_titles: string[] | null // '#12' is a line without a title
  waiting: number // to look for again in a few minutes
  active: boolean
}
