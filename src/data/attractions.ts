import { getCollection } from "astro:content";

export interface LocalizedField<T = string> {
  en: T;
  es: T;
  fr: T;
  pt: T;
}

export interface AttractionFaq {
  q: string;
  a: string;
}

export interface Attraction {
  id: string;
  name: LocalizedField<string>;
  description: LocalizedField<string>;
  distance: string;
  travelTime: string;
  category: 'historical' | 'nature' | 'cultural' | 'adventure';
  history: LocalizedField<string>;
  overview: LocalizedField<string>;
  howToGet: LocalizedField<string>;
  tips: LocalizedField<string[]>;
  faq: LocalizedField<AttractionFaq[]>;
  bestTime: LocalizedField<string>;
}

// file() loader store order is non-deterministic (docs) — sort by the parser's
// `order` index (JSON array order = business order).
const rawAttractions = (await getCollection("explore")).sort((a, b) =>
  a.data.order - b.data.order
);

export const attractions: Attraction[] = rawAttractions.map(({ data: attr }) => ({
  id: attr.id,
  name: {
    en: attr.name_en,
    es: attr.name_es,
    fr: attr.name_fr || attr.name_en,
    pt: attr.name_pt || attr.name_es
  },
  description: {
    en: attr.description_en,
    es: attr.description_es,
    fr: attr.description_fr || attr.description_en,
    pt: attr.description_pt || attr.description_es
  },
  distance: attr.distance,
  travelTime: attr.travelTime,
  category: attr.category,
  history: {
    en: attr.history_en,
    es: attr.history_es,
    fr: attr.history_fr || attr.history_en,
    pt: attr.history_pt || attr.history_es
  },
  overview: {
    en: attr.overview_en,
    es: attr.overview_es,
    fr: attr.overview_fr || attr.overview_en,
    pt: attr.overview_pt || attr.overview_es
  },
  howToGet: {
    en: attr.howToGet_en,
    es: attr.howToGet_es,
    fr: attr.howToGet_fr || attr.howToGet_en,
    pt: attr.howToGet_pt || attr.howToGet_es
  },
  tips: {
    en: attr.tips_en || [],
    es: attr.tips_es || [],
    fr: attr.tips_fr || attr.tips_en || [],
    pt: attr.tips_pt || attr.tips_es || []
  },
  faq: {
    en: attr.faq_en || [],
    es: attr.faq_es || [],
    fr: attr.faq_fr || attr.faq_en || [],
    pt: attr.faq_pt || attr.faq_es || []
  },
  bestTime: {
    en: attr.bestTime_en,
    es: attr.bestTime_es,
    fr: attr.bestTime_fr || attr.bestTime_en,
    pt: attr.bestTime_pt || attr.bestTime_es
  },
}));

// Iconos de categoría compartidos por el listado y el detalle de explore.
export const attractionCategoryIcons: Record<string, string> = {
  all: `<svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="3 6 9 3 15 6 21 3 21 18 15 21 9 18 3 21" /><line x1="9" y1="3" x2="9" y2="18" /><line x1="15" y1="6" x2="15" y2="21" /></svg>`,
  historical: `<svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M3 7h18M3 3h18M5 7v14M19 7v14M9 11v6M15 11v6" /></svg>`,
  nature: `<svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m8 3 4 8 5-5 5 15H2L8 3z" /></svg>`,
  cultural: `<svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22c5.523 0 10-4.477 10-10S17.523 2 12 2 2 6.477 2 12s4.477 10 10 10z" /><path d="M8 14s1.5 2 4 2 4-2 4-2" /><line x1="9" y1="9" x2="9.01" y2="9" /><line x1="15" y1="9" x2="15.01" y2="9" /></svg>`,
  adventure: `<svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m2 17 6-6 4 4 8-8" /><path d="M14 7h6v6" /></svg>`,
};
