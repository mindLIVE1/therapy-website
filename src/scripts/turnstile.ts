type TurnstileApi = {
  render(container: HTMLElement, options: Record<string, unknown>): string;
  execute(widgetId: string): void;
  reset(widgetId: string): void;
};

const apiWindow = window as Window & { turnstile?: TurnstileApi };
let scriptPromise: Promise<TurnstileApi> | undefined;

// Load only after a visitor submits a valid form. No form values are passed
// to Cloudflare; the server independently verifies the resulting token.
function loadApi(): Promise<TurnstileApi> {
  if (apiWindow.turnstile) return Promise.resolve(apiWindow.turnstile);
  if (scriptPromise) return scriptPromise;

  scriptPromise = new Promise<TurnstileApi>((resolve, reject) => {
    const script = document.createElement("script");
    const fail = () => {
      window.clearTimeout(timer);
      script.remove();
      scriptPromise = undefined;
      reject(new Error("Der Spamschutz konnte nicht geladen werden. Bitte versuchen Sie es erneut oder kontaktieren Sie mich per E-Mail."));
    };
    const timer = window.setTimeout(fail, 15_000);
    script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
    script.async = true;
    script.onerror = fail;
    script.onload = () => {
      if (!apiWindow.turnstile) return fail();
      // The load event already confirms that api.js has executed. Calling
      // turnstile.ready() here is unsupported for an async/defer script.
      window.clearTimeout(timer);
      resolve(apiWindow.turnstile);
    };
    document.head.append(script);
  });

  return scriptPromise;
}

export function contactProtection(container: HTMLElement | null, sitekey: string) {
  let widgetId: string | undefined;
  let pending: { resolve: (token: string) => void; reject: (error: Error) => void } | undefined;
  let timer: number | undefined;

  const settle = (token?: string, message?: string) => {
    if (!pending) return;
    const current = pending;
    pending = undefined;
    window.clearTimeout(timer);
    if (token) current.resolve(token);
    else current.reject(new Error(message || "Die Sicherheitsprüfung ist fehlgeschlagen. Bitte senden Sie das Formular erneut ab."));
  };

  return {
    async token(): Promise<string> {
      if (!container || !sitekey) {
        throw new Error("Der Spamschutz ist vorübergehend nicht verfügbar. Bitte kontaktieren Sie mich direkt per E-Mail.");
      }
      const api = await loadApi();
      if (widgetId === undefined) {
        widgetId = api.render(container, {
          sitekey,
          action: "contact",
          theme: "light",
          size: "flexible",
          language: "de",
          execution: "execute",
          appearance: "interaction-only",
          "response-field": false,
          retry: "never",
          "refresh-expired": "manual",
          "feedback-enabled": false,
          callback: (token: string) => settle(token),
          "error-callback": () => {
            settle(undefined, "Die Sicherheitsprüfung ist fehlgeschlagen. Bitte versuchen Sie es erneut oder kontaktieren Sie mich per E-Mail.");
            return true;
          },
          "expired-callback": () => settle(undefined, "Die Sicherheitsprüfung ist abgelaufen. Bitte senden Sie das Formular erneut ab."),
          "timeout-callback": () => settle(undefined, "Die Sicherheitsprüfung hat zu lange gedauert. Bitte versuchen Sie es erneut."),
          "unsupported-callback": () => settle(undefined, "Die Sicherheitsprüfung wird von diesem Browser nicht unterstützt. Bitte kontaktieren Sie mich per E-Mail."),
          "before-interactive-callback": () => {
            container.scrollIntoView({
              block: "center",
              behavior: window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth",
            });
          },
        });
      } else {
        api.reset(widgetId);
      }

      return new Promise<string>((resolve, reject) => {
        pending = { resolve, reject };
        timer = window.setTimeout(() => settle(undefined, "Die Sicherheitsprüfung hat zu lange gedauert. Bitte versuchen Sie es erneut oder schreiben Sie mir per E-Mail."), 120_000);
        try {
          api.execute(widgetId!);
        } catch {
          settle();
        }
      });
    },
    reset() {
      settle();
      if (widgetId !== undefined) apiWindow.turnstile?.reset(widgetId);
    },
  };
}
