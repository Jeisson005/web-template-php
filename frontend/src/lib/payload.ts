import type { Page, Message, Media } from './payload-types';
import { CMS_INTERNAL_URL, PUBLIC_CMS_URL } from './config';

export interface PayloadResponse<T> {
  docs: T[];
  totalDocs: number;
  limit: number;
  totalPages: number;
  page: number;
  pagingCounter: number;
  hasPrevPage: boolean;
  hasNextPage: boolean;
  prevPage: number | null;
  nextPage: number | null;
}

const BUILD_RETRIES = Number(process.env.BUILD_API_RETRIES ?? 3);
const BUILD_TIMEOUT_MS = Number(process.env.BUILD_API_TIMEOUT_MS ?? 15000);
const BUILD_STRICT_CMS = process.env.BUILD_STRICT_CMS === 'true' || process.env.BUILD_STRICT_CMS === '1';

const buildCache = new Map<string, Promise<any>>();

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

async function fetchWithRetries<T>(url: string): Promise<PayloadResponse<T>> {
  let lastError: Error | null = null;

  for (let attempt = 0; attempt <= BUILD_RETRIES; attempt += 1) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), BUILD_TIMEOUT_MS);

    try {
      const res = await fetch(url, {
        headers: { 'Content-Type': 'application/json' },
        signal: controller.signal,
      });

      if (res.ok) {
        return (await res.json()) as PayloadResponse<T>;
      }

      // 4xx client errors are not retried
      if (res.status >= 400 && res.status < 500 && res.status !== 429) {
        console.warn(`[CMS Client] Response ${res.status} ${res.statusText} from ${url}`);
        return emptyResponse<T>();
      }

      lastError = new Error(`HTTP ${res.status} ${res.statusText}`);
    } catch (error) {
      lastError = error as Error;
    } finally {
      clearTimeout(timer);
    }

    if (attempt < BUILD_RETRIES) {
      await sleep(500 * 2 ** attempt);
    }
  }

  const msg = `[CMS Client] CMS unavailable after ${BUILD_RETRIES + 1} attempts at ${url}: ${lastError?.message}`;
  if (BUILD_STRICT_CMS) {
    throw new Error(msg);
  }
  console.warn(msg);
  return emptyResponse<T>();
}

/**
 * Generic typed fetcher for CMS collections (Payload CMS & Micro-CMS PHP compatible)
 */
export async function fetchCollection<T>(
  collection: string,
  queryParams: Record<string, string> = {}
): Promise<PayloadResponse<T>> {
  const query = new URLSearchParams(queryParams).toString();
  const url = `${CMS_INTERNAL_URL}/api/${collection}${query ? `?${query}` : ''}`;

  if (!buildCache.has(url)) {
    const promise = fetchWithRetries<T>(url);
    buildCache.set(url, promise);
    promise.catch(() => buildCache.delete(url));
  }

  return buildCache.get(url) as Promise<PayloadResponse<T>>;
}

/**
 * Retrieve published pages for SSG compilation.
 * Resilient to collections with or without drafts enabled.
 */
export async function getPages(): Promise<Page[]> {
  const res = await fetchCollection<Page>('pages', { depth: '2', limit: '100' });
  return res.docs.filter((page: any) => !page._status || page._status === 'published');
}

/**
 * Retrieve a single published page by its unique slug.
 */
export async function getPageBySlug(slug: string): Promise<Page | null> {
  const res = await fetchCollection<Page>('pages', {
    'where[slug][equals]': slug,
    depth: '2',
  });
  const page = res.docs[0];
  if (!page) return null;
  if ((page as any)._status && (page as any)._status !== 'published') return null;
  return page;
}

function emptyResponse<T>(): PayloadResponse<T> {
  return {
    docs: [],
    totalDocs: 0,
    limit: 10,
    totalPages: 0,
    page: 1,
    pagingCounter: 1,
    hasPrevPage: false,
    hasNextPage: false,
    prevPage: null,
    nextPage: null,
  };
}

export { CMS_INTERNAL_URL, PUBLIC_CMS_URL };
