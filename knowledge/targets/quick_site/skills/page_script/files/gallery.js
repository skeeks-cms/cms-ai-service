/* Листание фото кнопками, стрелками и пальцем. Без скрипта все фото стоят друг под другом, кнопки спрятаны.
   Разметка: <section data-gallery tabindex="0"> с <figure>…</figure> подряд и <div data-steps hidden> с <button type="button" data-prev>Назад</button>
   <span data-place aria-live="polite"></span> <button type="button" data-next>Дальше</button>. */
document.querySelectorAll("[data-gallery]").forEach(box => {
  const slides = [...box.querySelectorAll("figure")];
  const steps = box.querySelector("[data-steps]");
  if (slides.length < 2 || !steps) return;
  let now = 0, from = null;
  const go = to => {
    now = (to + slides.length) % slides.length;
    slides.forEach((slide, i) => { slide.hidden = i !== now; });
    box.querySelector("[data-place]").textContent = `${now + 1} из ${slides.length}`;
  };
  box.querySelector("[data-next]").addEventListener("click", () => go(now + 1));
  box.querySelector("[data-prev]").addEventListener("click", () => go(now - 1));
  box.addEventListener("keydown", event => {
    if (event.key === "ArrowRight") go(now + 1);
    else if (event.key === "ArrowLeft") go(now - 1);
  });
  box.addEventListener("pointerdown", event => { from = event.clientX; });
  box.addEventListener("pointerup", event => {
    if (from !== null && Math.abs(event.clientX - from) > 40) go(now + (event.clientX < from ? 1 : -1));
    from = null;
  });
  steps.hidden = false;
  go(0);
});
