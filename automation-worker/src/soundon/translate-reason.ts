import type { Page } from "playwright";

const normalize = (value: string): string => value.trim().replace(/\s+/g, " ").replace(/\.$/, "").toLowerCase();
const escapes: Record<string, string> = { n: "\n", r: "\r", t: "\t", b: "\b", f: "\f", v: "\v" };
/** The object inside JSON.parse('...'): first the JavaScript escapes, then the JSON. */
const decode = (raw: string): Record<string, string> => JSON.parse(raw.replace(/\\(?:x([0-9a-f]{2})|u([0-9a-f]{4})|(.))/gi,
    (_match, hex?: string, unicode?: string, char?: string) => hex || unicode
        ? String.fromCharCode(parseInt((hex ?? unicode)!, 16)) : escapes[char!] ?? char!)) as Record<string, string>;

/** SoundOn ships its own Indonesian text for every rejection reason in its web bundle. */
export function indonesianReasons(script: string): Map<string, string> {
    const reasons = new Map<string, string>();
    const languages = [...script.matchAll(/(?:[,{]"?([\w-]+)"?:)?JSON\.parse\('([^'\\]*(?:\\.[^'\\]*)*)'\)/g)]
        .filter((block) => block[2]!.includes('"reject_reason_'))
        .map((block) => ({ name: block[1], texts: decode(block[2]!) }));
    const indonesian = languages.find((language) => language.name === "id")?.texts;
    if (!indonesian) return reasons;
    for (const { texts } of languages) for (const [key, text] of Object.entries(texts)) {
        const source = normalize(text);
        if (key.startsWith("reject_reason_") && indonesian[key] && !reasons.has(source)) reasons.set(source, indonesian[key]);
    }
    return reasons;
}

let cached: { url: string; reasons: Map<string, string> } | null = null;

/** Each line in Indonesian; a line SoundOn has no translation for stays as it was read. */
export async function translateReason(page: Page, reason: string): Promise<string> {
    try {
        const urls = await page.locator("script[src]").evaluateAll((scripts) => scripts.map((script) => (script as HTMLScriptElement).src));
        if (!cached || !urls.includes(cached.url)) {
            for (const url of urls) {
                const reasons = await page.context().request.get(url, { timeout: 30_000 })
                    .then(async (response) => indonesianReasons(await response.text())).catch(() => null);
                if (reasons?.size) { cached = { url, reasons }; break; }
            }
        }
    } catch { /* The original reason is still worth sending. */ }
    return reason.split("\n").map((line) => cached?.reasons.get(normalize(line)) ?? line).join("\n");
}
