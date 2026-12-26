/* Расчёт цены: размер, вариант и дополнения. Цены — только от человека, здесь они для примера.
   Разметка: <div data-calc> (не form: форму сайт примет за потерянную заявку) с <input name="area" type="number">, <input type="radio" name="kind" value="low" checked>, <input type="checkbox" data-extra="5000">
   и <output data-sum>от 9 000 ₽</output> — итог для начальных значений стоит сразу. Рядом — телефон или кнопка связи. */
const box = document.querySelector("[data-calc]");
if (box) {
  const sum = box.querySelector("[data-sum]");
  const rates = new Map([["low", 900], ["mid", 1400], ["top", 2100]]);
  const money = new Intl.NumberFormat("ru-RU", {style: "currency", currency: "RUB", maximumFractionDigits: 0});
  const count = () => {
    const area = Math.max(1, Number(box.querySelector("[name=area]").value) || 1);
    const kind = box.querySelector("[name=kind]:checked")?.value ?? "low";
    const extra = [...box.querySelectorAll("[data-extra]:checked")].reduce((all, item) => all + Number(item.dataset.extra), 0);
    sum.textContent = `от ${money.format(area * rates.get(kind) + extra)}`;
  };
  box.addEventListener("input", count);
  count();
}
