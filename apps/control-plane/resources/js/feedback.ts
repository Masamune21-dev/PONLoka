import { ref, shallowRef } from "vue";
type Kind = "success" | "error" | "info";
type Notice = { id: number; message: string; kind: Kind; en: boolean };
type Confirmation = {
    title: string;
    message: string;
    accept: string;
    en: boolean;
};
export const notices = ref<Notice[]>([]);
export const prompt = shallowRef<Confirmation | null>(null);
let next = 0;
let resolvePrompt: ((ok: boolean) => void) | undefined;
export function dismiss(id: number) {
    notices.value = notices.value.filter((item) => item.id !== id);
}
export function notify(message: string, kind: Kind = "success") {
    const id = ++next;
    notices.value = [
        ...notices.value.filter((n) => n.message !== message),
        { message, kind, id, en: document.documentElement.lang === "en" },
    ].slice(-3);
    window.setTimeout(() => dismiss(id), kind === "error" ? 8500 : 4500);
}
export function confirmAction(
    title: string,
    message: string,
    accept: string,
    en: boolean,
) {
    if (prompt.value) return Promise.resolve(false);
    return new Promise<boolean>((resolve) => {
        resolvePrompt = resolve;
        prompt.value = { title, message, accept, en };
    });
}
export function answer(ok: boolean) {
    const resolve = resolvePrompt;
    resolvePrompt = undefined;
    prompt.value = null;
    resolve?.(ok);
}
