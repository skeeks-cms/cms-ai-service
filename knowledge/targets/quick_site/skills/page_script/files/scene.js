/* Предмет в руках посетителя: слои раздвигаются мышью, пальцем и стрелками, кнопки меняют начинку. Разметка — scene.html: без скрипта предмет раскрыт, варианты видны все.
   Свой предмет двигай так же: одно число (--open) и стили, которые от него зависят, — поворот, разрез, «до и после». */
document.querySelectorAll("[data-layers]").forEach(scene => {
  const view = scene.querySelector("[data-view]");
  if (!view) return;
  let now = 1, grip = null;
  const set = value => {
    now = Math.min(1, Math.max(0, value));
    view.style.setProperty("--open", String(now));
    view.setAttribute("aria-valuenow", String(Math.round(now * 100)));
    view.setAttribute("aria-valuetext", now < 0.1 ? "собран" : `раскрыт на ${Math.round(now * 100)} %`);
  };
  view.setAttribute("role", "slider");
  view.setAttribute("tabindex", "0");
  view.setAttribute("aria-label", view.dataset.label);
  view.setAttribute("aria-valuemin", "0");
  view.setAttribute("aria-valuemax", "100");

  // Палец ведёт предмет вбок, а вверх и вниз по-прежнему листает страницу (touch-action: pan-y).
  view.addEventListener("pointerdown", event => {
    grip = {x: event.clientX, was: now};
    view.classList.remove("is-free");
    view.setPointerCapture(event.pointerId);
  });
  view.addEventListener("pointermove", event => { if (grip) set(grip.was + (event.clientX - grip.x) / (view.clientWidth * 0.6)); });
  const drop = () => { grip = null; view.classList.add("is-free"); };
  view.addEventListener("pointerup", drop);
  view.addEventListener("pointercancel", drop);
  const steps = new Map([["ArrowRight", 0.1], ["ArrowUp", 0.1], ["ArrowLeft", -0.1], ["ArrowDown", -0.1], ["Home", -1], ["End", 1]]);
  view.addEventListener("keydown", event => {
    if (!steps.has(event.key)) return;
    event.preventDefault();
    set(now + steps.get(event.key));
  });

  const pick = scene.querySelector("[data-pick]");
  const about = [...scene.querySelectorAll("[data-about]")];
  if (pick && about.length > 1) {
    const buttons = [...pick.querySelectorAll("button")];
    const choose = kind => {
      about.forEach(item => {
        item.hidden = item.dataset.about !== kind;
        if (!item.hidden) view.style.setProperty("--core", item.dataset.color);
      });
      buttons.forEach(button => button.setAttribute("aria-pressed", String(button.dataset.kind === kind)));
    };
    buttons.forEach(button => button.addEventListener("click", () => choose(button.dataset.kind)));
    pick.hidden = false;
    choose(buttons.at(0).dataset.kind);
  }

  // Первый показ: предмет собран и раскрывается сам, один раз, — так видно, что он живой.
  set(1);
  if ("IntersectionObserver" in window && !matchMedia("(prefers-reduced-motion: reduce)").matches) {
    set(0);
    const seen = new IntersectionObserver(entries => {
      if (!entries.some(entry => entry.isIntersecting)) return;
      seen.disconnect();
      view.classList.add("is-free");
      setTimeout(() => { if (!grip) set(1); }, 300);
    }, {threshold: 0.4});
    seen.observe(view);
  }
});
