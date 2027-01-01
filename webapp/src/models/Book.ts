import type { Review } from './Review'
import type { Tag } from './Tag'

export type ReadingStatus = 'want_to_read' | 'reading' | 'read' | 'abandoned' | 'on_hold' | 're_reading'
export type BookFormat = 'paperback' | 'hardcover' | 'pocket' | 'ebook' | 'audiobook'
export type AsinStatus = 'pending' | 'processing' | 'completed' | 'failed'

export interface TextSegment {
  text: string
  style: string[]
}

export interface DescriptionBlock {
  type: 'paragraph' | 'list'
  content?: TextSegment[]
  text?: string // Legacy support
  items?: TextSegment[][] | string[] // Legacy support
}

export interface AmazonLink {
  region: string
  label: string
  url: string
  domain: string
}

export interface Book {
  addedIn?: Date | string | number
  amazon_asin?: string
  amazon_buy_link?: string
  amazon_links?: AmazonLink[]
  amazon_other_edition?: boolean // the links are of another edition of the work
  amazon_rating?: number
  amazon_rating_count?: number
  amazon_region?: string
  asin_processed_at?: string
  asin_status?: AsinStatus
  authors?: string
  categories?: string | string[]
  created_at?: string
  description?: string
  formatted_description?: DescriptionBlock[]
  edition?: string
  editions_count?: number // covers to choose from
  format?: BookFormat | null
  found_title?: string | null // search: the title that was found, when the cover shown has another one
  google_id?: string
  id: string
  industry_identifiers?: string | { identifier: string; type: string }[]
  isbn?: string
  ISBN?: string
  language: string
  link?: string
  other_editions?: Book[] // search: editions that only the book APIs know
  page_count?: number
  pivot?: {
    added_at?: string
    book_id: string
    created_at?: string
    is_private?: boolean
    own_format?: BookFormat | null // what the reader says their copy is
    position?: number | null // custom shelf order, set by dragging
    rating?: number
    read_at?: string
    read_in?: string
    reading_status?: ReadingStatus
    review?: string
    status?: 'to_read' | 'reading' | 'read' // Legacy field
    updated_at?: string
    user_id: string
  }
  published_date?: string | null
  publisher?: string
  readIn?: string | number
  reviews?: Review[]
  subtitle?: string | null
  tags?: Tag[]
  thumbnail?: string | null
  title: string
  updated_at?: string
  work_id?: number | null // the same for every edition
}

export interface GoogleBook {
  id: string
  kind: string
  selfLink: string
  volumeInfo: {
    authors: string[]
    categories?: string[]
    description: string
    imageLinks: {
      smallThumbnail: string
      thumbnail: string
    }
    industryIdentifiers: [
      {
        identifier: string
        type: string
      }
    ]
    language?: string
    pageCount?: number
    publishedDate?: string
    publisher?: string
    title: string
  }
}
