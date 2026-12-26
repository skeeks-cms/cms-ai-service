/* Отбор работ, блюд, размеров. Без скрипта видны все карточки, а кнопки отбора спрятаны.
   Разметка: <div data-filters hidden> с <button type="button" data-filter="all" aria-pressed="true">Все</button> и <button type="button" data-filter="wood">Дерево</button>,
   <p data-left aria-live="polite"></p>, <div data-works> с карточками data-kind="wood stone". */
const list = document.querySelector("[data-works]");
const bar = document.querySelector("[data-filters]");
if (list && bar) {
  const buttons = [...bar.querySelectorAll("[data-filter]")];
  const show = kind => {
    let left = 0;
    for (const card of list.children) {
      card.hidden = kind !== "all" && !card.dataset.kind.split(" ").includes(kind);
      left += card.hidden ? 0 : 1;
    }
    buttons.forEach(button => button.setAttribute("aria-pressed", String(button.dataset.filter === kind)));
    document.querySelector("[data-left]").textContent = `Показано: ${left}`;
  };
  buttons.forEach(button => button.addEventListener("click", () => show(button.dataset.filter)));
  bar.hidden = false;
}
