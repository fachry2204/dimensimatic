import { expect, it, vi } from "vitest";
import type { Page } from "playwright";
import { translateReason } from "./translate-reason.js";

// Same shape as SoundOn's bundle: one escaped JSON.parse('...') per language.
const bundle = String.raw`a={"pt-BR":JSON.parse('{"reject_reason_1":"\xc1udio: amostra."}'),en:a(1),id:JSON.parse('{"reject_reason_1":"Audio: dugaan sampel tanpa izin. Hubungi SoundOn.","reject_reason_2":"Genre: tidak bisa \\"Lagu\' Anak\\""}'),ja:JSON.parse('{}')};b=JSON.parse('{"reject_reason_1":"Audio: Suspected sample. Contact SoundOn.","reject_reason_2":"Genre: cannot be \\"Children\'s\\""}')`;
const page = (get: () => Promise<unknown>) => ({
    locator: () => ({ evaluateAll: async () => ["https://cdn.test/index.js"] }),
    context: () => ({ request: { get } }),
}) as unknown as Page;

it("keeps the reason when the SoundOn bundle cannot be read", async () => {
    expect(await translateReason(page(async () => { throw new Error("offline"); }), "Audio: Suspected sample.")).toBe("Audio: Suspected sample.");
});

it("replaces known reasons with SoundOn's Indonesian text and loads the bundle once", async () => {
    const get = vi.fn(async () => ({ text: async () => bundle }));
    const reason = "Audio: suspected sample. Contact SoundOn.\nGenre: cannot be \"Children's\"\nSomething new";
    const expected = "Audio: dugaan sampel tanpa izin. Hubungi SoundOn.\nGenre: tidak bisa \"Lagu' Anak\"\nSomething new";
    expect(await translateReason(page(get), reason)).toBe(expected);
    expect(await translateReason(page(get), reason)).toBe(expected);
    expect(get).toHaveBeenCalledTimes(1);
});
