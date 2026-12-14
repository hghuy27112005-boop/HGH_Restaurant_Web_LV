const dataOf = response => response?.data?.data ?? response?.data;

/** The selected dish is authoritative; secondary menu/type failures must not hide it. */
export async function loadDishDetailData(id, api) {
    const [list, types, selected] = await Promise.allSettled([
        api.getAll(), api.getDishTypes(), id ? api.getDetail(id) : Promise.resolve(null),
    ]);
    if (id && selected.status === 'rejected') throw selected.reason;
    if (!id && list.status === 'rejected') throw list.reason;
    let dishes = list.status === 'fulfilled' && Array.isArray(dataOf(list.value)) ? dataOf(list.value) : [];
    if (id) {
        const detail = dataOf(selected.value);
        if (!detail || String(detail.dish_id) !== String(id)) throw new Error('Invalid dish detail response');
        const exists = dishes.some(dish => String(dish.dish_id) === String(id));
        dishes = exists ? dishes.map(dish => String(dish.dish_id) === String(id) ? detail : dish) : [...dishes,detail];
    }
    return {dishes,types:types.status === 'fulfilled' && Array.isArray(dataOf(types.value)) ? dataOf(types.value) : []};
}
