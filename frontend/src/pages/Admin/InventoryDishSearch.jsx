import React, {useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import api from '../../services/api';
import {IngredientSearch} from './InventorySearch';
import {displayName} from './inventoryUtils';

export default function InventoryDishSearch({rows, onIngredientApply, onApply, onReset, onError}) {
    const {t, i18n} = useTranslation();
    const [dishes,setDishes] = useState([]);
    const [missing,setMissing] = useState([]);
    const [busy,setBusy] = useState(false);
    const request = useRef(0);
    const name = dish => displayName(i18n.resolvedLanguage?.startsWith('en') ? dish.dish_name_en : dish.dish_name);
    useEffect(() => {
        const controller = new AbortController();
        api.get('/admin/dishes',{signal:controller.signal}).then(({data}) => setDishes(data)).catch(error => {if (!controller.signal.aborted) onError(error);});
        return () => {controller.abort(); request.current++;};
    },[]);
    const submit = async ({mode, value}) => {
        if (mode !== 'dish') {setMissing([]); request.current++; setBusy(false); onApply(null); onIngredientApply({mode,value}); return;}
        const matches = dishes.filter(dish => name(dish).toLocaleLowerCase().includes(value.trim().toLocaleLowerCase()));
        const id = ++request.current;
        setBusy(true);
        try {
            const exact = matches.filter(dish => name(dish).toLocaleLowerCase() === value.trim().toLocaleLowerCase());
            const results = await Promise.all((exact.length ? exact : matches).map(dish => api.get(`/admin/dishes/${dish.dish_id}/ingredient-stock`)));
            if (id !== request.current) return;
            onApply([...new Set(results.flatMap(({data}) => data.data.map(row => row.ingredient_id)))]);
            setMissing(results.flatMap(({data}) => data.missing_ingredients || []));
            onIngredientApply({mode: '',value: ''});
        } catch (error) {if (id === request.current) onError(error);}
        finally {if (id === request.current) setBusy(false);}
    };
    return <div className="inventory-dish-search"><IngredientSearch rows={rows} dishes={dishes} busy={busy} onApply={submit} onReset={() => {setMissing([]); request.current++; setBusy(false); onReset();}} />{missing.length > 0 && <p className="inventory-missing-ingredients" role="status">{t('inventory.missingDishIngredients', {names: [...new Set(missing.map(row => displayName(i18n.resolvedLanguage?.startsWith('en') ? row.name_en : row.name_vi)).filter(Boolean))].join(', ')})}</p>}</div>;
}
