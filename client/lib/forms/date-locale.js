// The words a date field shows, in the form's language (its messages are in i18n/lang/*.json).

// Box placeholders, from Reka UI's table (src/shared/date/placeholders.ts, MIT), for the
// languages OpnForm offers. Others use English.
const PLACEHOLDERS = {
  ar: { year: 'سنة', month: 'شهر', day: 'يوم' },
  bn: { year: 'yyyy', month: 'মিমি', day: 'dd' },
  ca: { year: 'aaaa', month: 'mm', day: 'dd' },
  cs: { year: 'rrrr', month: 'mm', day: 'dd' },
  de: { year: 'jjjj', month: 'mm', day: 'tt' },
  en: { year: 'yyyy', month: 'mm', day: 'dd' },
  es: { year: 'aaaa', month: 'mm', day: 'dd' },
  eu: { year: 'uuuu', month: 'hh', day: 'ee' },
  fr: { year: 'aaaa', month: 'mm', day: 'jj' },
  gl: { year: 'aaaa', month: 'mm', day: 'dd' },
  hu: { year: 'éééé', month: 'hh', day: 'nn' },
  it: { year: 'aaaa', month: 'mm', day: 'gg' },
  ja: { year: '年', month: '月', day: '日' },
  ko: { year: '연도', month: '월', day: '일' },
  nl: { year: 'jjjj', month: 'mm', day: 'dd' },
  pl: { year: 'rrrr', month: 'mm', day: 'dd' },
  pt: { year: 'aaaa', month: 'mm', day: 'dd' },
  ru: { year: 'гггг', month: 'мм', day: 'дд' },
  sk: { year: 'rrrr', month: 'mm', day: 'dd' },
  sr: { year: 'gggg', month: 'mm', day: 'dd' }, // OpnForm's Serbian is written in Latin letters.
  sv: { year: 'åååå', month: 'mm', day: 'dd' },
  tr: { year: 'yyyy', month: 'aa', day: 'gg' },
  uk: { year: 'рррр', month: 'мм', day: 'дд' },
  zh: { year: '年', month: '月', day: '日' },
}

function language(locale) {
  try {
    return new Intl.Locale(locale).language
  } catch {
    return 'en'
  }
}

export function placeholders(locale) {
  return { ...(PLACEHOLDERS[language(locale)] ?? PLACEHOLDERS.en), hour: '--', minute: '--' }
}

/** "year", "month", "day", "hour", "minute" in the form's language, for screen readers. */
export function fieldNames(locale) {
  const names = { year: 'year', month: 'month', day: 'day', hour: 'hour', minute: 'minute' }
  try {
    const display = new Intl.DisplayNames([locale, 'en'], { type: 'dateTimeField' })
    for (const key of Object.keys(names)) names[key] = display.of(key) ?? names[key]
  } catch {
    // English names stay.
  }
  return names
}

/** The words for AM and PM, and whether the language writes them before the hour (上午 10:30). */
export function dayPeriods(locale) {
  const words = time => {
    try {
      const parts = new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', hour12: true, timeZone: 'UTC' })
        .formatToParts(Date.UTC(2000, 0, 1, time))
      const index = parts.findIndex(p => p.type === 'dayPeriod')
      return { word: parts[index]?.value ?? null, before: index > -1 && index < parts.findIndex(p => p.type === 'hour') }
    } catch {
      return { word: null, before: false }
    }
  }
  // 10 am and 3 pm: some languages also have words for noon, evening and night (iPhone gives
  // 晚上 for 9 pm in Chinese), and these two hours only ever get the plain AM and PM words.
  const am = words(10)
  const pm = words(15)
  return { AM: am.word ?? 'AM', PM: pm.word ?? 'PM', before: am.before }
}
