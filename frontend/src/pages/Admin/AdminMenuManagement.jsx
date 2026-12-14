import React, { useState, useEffect, useRef } from 'react';
import { adminAPI, dishAPI, adminDishSuggestionAPI } from '../../services/api';
import { TableLoading, Badge, Modal } from '../../components/Shared';
import { AdminPageShell, StatCard } from '../../components/AdminUI';
import { translateDishName, matchesDishSearch } from '../../dishTranslations';
import i18n from '../../i18n';
import { useTranslation } from 'react-i18next';
import { translateDishInstructions, translateIngredients } from '../Menu/DishDetailPage';

import { API_BASE_URL } from '../../apiConfig';
import DishIngredientStockModal from './DishIngredientStockModal';
import DishBudgetRow from './DishBudgetRow';
import { matchesRecipeIngredient, sameRecipeIngredients, mergeRecipeQuantities, hasCompleteRecipeQuantities, fixedQuantityMismatches } from './dishRecipeQuantities';

// Xây dựng URL hình ảnh đúng theo backend/public/dishes
// - Nếu image_url là URL đầy đủ (http/https) -> giữ nguyên
// - Nếu image_url đã có sẵn tiền tố "dishes/" hoặc "/dishes/" -> bỏ đi để tránh bị lặp
// - Cuối cùng luôn ghép lại đúng 1 lần: {API_BASE_URL}/dishes/{filename}
const getImageUrl = (imageUrl) => {
    if (!imageUrl) return '';
    if (imageUrl.startsWith('http://') || imageUrl.startsWith('https://')) {
        return imageUrl;
    }
    const cleanPath = imageUrl.replace(/^\/?(dishes\/)?/, '');
    return `${API_BASE_URL}/dishes/${cleanPath}`;
};

const formatMenuCurrency = (amount, language) => {
    const value = Number(amount ?? 0).toLocaleString(language === 'en' ? 'en-US' : 'vi-VN');
    return language === 'en' ? `${value} VND` : `${value}đ`;
};

const STATUS_FILTERS = [
    { id: 'all', key: 'adminDish.statusFilterAll' },
    { id: 'available', key: 'adminDish.statusAvailable' },
    { id: 'unpublished', key: 'adminDish.statusUnpublished' },
    { id: 'hidden', key: 'adminDish.statusHidden' },
    { id: 'out_of_stock', key: 'adminDish.statusOutOfStock' },
    { id: 'bestseller', key: 'adminDish.statusFilterBestseller' },
];

const getDishMenuStatus = (dish) => {
    if (!dish.has_published_recipe) return 'unpublished';
    if (!dish.is_active) return 'hidden';
    if (!dish.inventory_available) return 'out_of_stock';
    return 'available';
};

const IngredientQuantityTables = ({ dish, language, t }) => {
    const measurements = dish?.recipe_measurements || [];
    return <div className="grid min-w-0 grid-cols-1 items-start gap-4 lg:grid-cols-2">
        {[false, true].map((variable) => {
            const rows = measurements.filter((row) => Boolean(row.is_variable) === variable);
            const title = t(variable ? 'adminDish.variableIngredientQuantities' : 'adminDish.fixedIngredientQuantities');
            return <section key={String(variable)} className="dish-quantity-panel min-w-0 rounded-lg border border-red-600 bg-red-50 p-4">
                <h3 className="mb-2 font-semibold text-red-700">{title}</h3>
                <p className="mb-3 text-sm text-gray-600">{t(variable ? 'adminDish.variableQuantitiesHelp' : 'adminDish.fixedQuantitiesHelp')}</p>
                <div className="max-w-full overflow-x-auto" role="region" aria-label={title} tabIndex={0}>
                    <table className="w-full table-auto text-sm">
                        <thead><tr>
                            <th scope="col" className="px-2 py-2 text-left">{t('adminDish.quantityIngredient')}</th>
                            {['Low', 'Standard', 'High'].map((tier) => <th key={tier} scope="col" className="whitespace-nowrap px-2 py-2 text-center">{t(`pricing.portion${tier}`)}</th>)}
                        </tr></thead>
                        <tbody>{rows.length ? rows.map((row) => {
                            const ingredient = dish?.ingredient_rules?.find((rule) => String(rule.ingredient_id) === String(row.ingredient_id))?.ingredient;
                            const name = language === 'en' ? ingredient?.ingredient_name : ingredient?.ingredient_name_vi;
                            const unit = ['small_loaf', 'large_loaf', 'unit'].includes(row.quantity_unit)
                                ? t(`adminDish.quantityUnit_${row.quantity_unit}`) : row.quantity_unit;
                            return <tr key={row.ingredient_id} className="border-t border-red-200">
                                <th scope="row" className="break-words px-2 py-2 text-left font-normal">{name || t('adminDish.quantityIngredientUnknown')}</th>
                                {['low', 'standard', 'high'].map((tier) => <td key={tier} className="whitespace-nowrap px-2 py-2 text-center">{row[`quantity_${tier}`] == null || row[`quantity_${tier}`] === '' ? '—' : <>{Number(row[`quantity_${tier}`]).toLocaleString(language === 'en' ? 'en-US' : 'vi-VN')} {unit}</>}</td>)}
                            </tr>;
                        }) : <tr><td colSpan={4} className="px-2 py-4 text-center text-gray-600">{t(variable ? 'adminDish.noVariableQuantities' : 'adminDish.noFixedQuantities')}</td></tr>}</tbody>
                    </table>
                </div>
            </section>;
        })}
    </div>;
};

const quantityKey = (item) => item._quantityKey ?? item.ingredient_id;

const NO_SPIN = '[appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none';
const PRICE_GROUPS = {
    small: { low: 12000, standard: 15000, high: 20000 },
    medium: { low: 25000, standard: 30000, high: 40000 },
    large: { low: 35000, standard: 40000, high: 50000 },
};
const quantityUnitLabel = (unit) => unit === 'ml' || unit === 'g' ? unit : '—';
const defaultQuantityStep = (category, unit) => (
    ['small_loaf', 'large_loaf', 'unit'].includes(unit) ? 1
        : unit === 'kg' ? 1
            : category === 'protein' ? 10
            : ['mushroom', 'other'].includes(category) ? 25
                    : 50
);
const ingredientNameForLanguage = (ingredient, language) => String(
    ingredient[language === 'en' ? 'name_en' : 'name_vi']
    || ingredient.name
    || ingredient.ingredient_name
    || ingredient.ingredient_name_vi
    || ''
).trim();
const classifyIngredient = (ingredient) => {
    const name = `${ingredient.name_vi || ''} ${ingredient.name_en || ''}`.toLocaleLowerCase();
    if (/nấm|mushroom/.test(name)) return 'mushroom';
    if (/thịt|bò|heo|lợn|gà|cá|tôm|mực|trứng|đậu hũ|beef|pork|chicken|fish|shrimp|squid|egg|tofu/.test(name)) return 'protein';
    if (/bánh phở|phở|bún|mì|hủ tiếu|bánh mì|rice noodle|noodle|bread/.test(name)) return 'starch';
    return 'fixed';
};
const MIN_FIXED_COST = 1000;
const MAX_FIXED_COST = 10000;
const validFixedCost = (value, hasFixedIngredients) => {
    const cost = Number(value);
    return String(value ?? '').trim() !== ''
        && ((cost === 0 && !hasFixedIngredients) || (cost >= MIN_FIXED_COST && cost <= MAX_FIXED_COST));
};

const quantityPayload = (ingredient) => {
    const category = ingredient.quantity_category || classifyIngredient(ingredient);
    const unit = ingredient.quantity_unit;
    return {
        ingredient_id: Number(ingredient.ingredient_id),
        category,
        unit,
        ...(category !== 'fixed' && {
            cost_per_unit: ingredient.cost_per_unit,
            step: ingredient.quantity_step ?? defaultQuantityStep(category, unit),
            minimum_quantity: ingredient.minimum_quantity,
            maximum_quantity: ingredient.maximum_quantity,
        }),
    };
};
const stockUnit = ingredient => ingredient.stock_quantity_unit ?? ingredient.quantity_unit;
const usesMeasuredStock = ingredient => ['g', 'ml'].includes(stockUnit(ingredient));
const savedIngredientRows = (dish) => {
    const measurements = new Map((dish.recipe_measurements || []).map((row) => [Number(row.ingredient_id), row]));
    return (dish.ingredient_rules || []).map((rule) => {
        const ingredient = rule.ingredient || {};
        const measurement = measurements.get(Number(ingredient.ingredient_id || rule.ingredient_id));
        const nameVi = ingredient.ingredient_name_vi || ingredient.name_vi || ingredient.ingredient_name || '';
        const nameEn = ingredient.ingredient_name || ingredient.name_en || ingredient.ingredient_name_vi || '';
        return {
            ...ingredient,
            ingredient_id: Number(ingredient.ingredient_id || rule.ingredient_id),
            name: i18n.resolvedLanguage?.startsWith('en') ? nameEn : nameVi,
            name_vi: nameVi,
            name_en: nameEn,
            role: rule.role || 'required_replaceable',
            stock_settings_locked: true,
            stock_quantity_unit: ingredient.quantity_unit ?? 'portion',
            quantity_category: dish.recipe_quantity_categories?.[rule.ingredient_id] || (measurement ? (measurement.is_variable ? (ingredient.quantity_category !== 'fixed' ? ingredient.quantity_category : 'other') : 'fixed') : (ingredient.quantity_category || 'fixed')),
            quantity_unit: measurement?.quantity_unit || ingredient.quantity_unit || 'g',
            cost_per_unit: ingredient.cost_per_unit ?? '',
            quantity_step: ingredient.quantity_step ?? defaultQuantityStep(ingredient.quantity_category || classifyIngredient(ingredient), ingredient.quantity_unit || 'g'),
            minimum_quantity: measurement?.minimum_quantity ?? measurement?.quantity_low ?? '',
            maximum_quantity: measurement?.maximum_quantity ?? measurement?.quantity_high ?? '',
            fixed_stock_quantity: measurement?.quantity_unit === ingredient.quantity_unit ? measurement?.quantity_standard : null,
            saved_measurement: measurement,
        };
    });
};

const convertImageToJpeg = async (file) => {
    if (file.type === 'image/jpeg') {
        const baseName = file.name.replace(/\.[^.]+$/, '');
        return new File([file], `${baseName}.jpg`, { type: 'image/jpeg', lastModified: file.lastModified });
    }

    const bitmap = await createImageBitmap(file);
    const canvas = document.createElement('canvas');
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    const context = canvas.getContext('2d');
    if (!context) {
        bitmap.close();
        throw new Error('Could not prepare image conversion.');
    }
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0);
    bitmap.close();

    const blob = await new Promise((resolve, reject) => {
        canvas.toBlob((result) => {
            if (result) resolve(result);
            else reject(new Error('Could not convert image to JPEG.'));
        }, 'image/jpeg', 0.92);
    });
    const baseName = file.name.replace(/\.[^.]+$/, '');
    return new File([blob], `${baseName}.jpg`, { type: 'image/jpeg', lastModified: file.lastModified });
};

const AdminMenuManagement = () => {
    const { t } = useTranslation();
    const [budgetExceededTiers, setBudgetExceededTiers] = useState([]);
    const renderMsg = (message) => message === 'adminDish.quantityBudgetExceeded'
        ? t(message, {tiers: budgetExceededTiers.map(tier => t(`adminDish.budgetPortions.${tier}`)).join(', ')}) :
        typeof message === 'string' && /^(adminDish|dishCommunity|inputValidation)\./.test(message) ? t(message) : message;
    const [dishes, setDishes] = useState([]);
    const [stockDish, setStockDish] = useState(null);
    const [savedDraftVersion, setSavedDraftVersion] = useState(null);
    const [draftLoading, setDraftLoading] = useState(false);
    const [dishTypes, setDishTypes] = useState([]);
    const [loading, setLoading] = useState(true);

    // Bộ lọc / chế độ xem
    const [typeFilter, setTypeFilter] = useState(''); // '' = tất cả loại
    const [statusFilter, setStatusFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [viewMode, setViewMode] = useState('table'); // 'table' | 'grid' | 'rating'
    const [ratingStats, setRatingStats] = useState({}); // { [dish_id]: { review_count, avg_rating } }
    const [reviewDish, setReviewDish] = useState(null); // món đang được xem đánh giá chi tiết
    const [reviewList, setReviewList] = useState([]); // các đánh giá đã tải của món đang xem
    const [reviewSummary, setReviewSummary] = useState(null); // { review_count, avg_rating }
    const [reviewPage, setReviewPage] = useState(1);
    const [reviewHasMore, setReviewHasMore] = useState(false);
    const [reviewLoading, setReviewLoading] = useState(false);
    const [customerSuggestions, setCustomerSuggestions] = useState([]);
    const [editingSuggestionId, setEditingSuggestionId] = useState(null);

    // Modal state
    const [isModalOpen, setIsModalOpen] = useState(false);
    const [editMode, setEditMode] = useState(false);
    const [isEditing, setIsEditing] = useState(false);
    const [selectedDishId, setSelectedDishId] = useState(null);
    const [busy, setBusy] = useState(false);

    // Thông báo / xác nhận dạng modal (thay cho alert / window.confirm)
    const [alertMessage, setAlertMessage] = useState('');
    const [confirmState, setConfirmState] = useState(null); // { key, values, onConfirm } | null

    // Form state
    const [formData, setFormData] = useState({
        dish_name: '',
        type_id: '',
        price: 30000,
        price_group: 'medium',
        minimum_gross_margin_percent: 10,
        tax_percent_included: 0,
        fixed_cost_per_serving: 0,
        ingredients: '',
        recipe_instructions: '',
    });
    const [draftIngredients, setDraftIngredients] = useState([]);
    const [confirmedIngredients, setConfirmedIngredients] = useState([]);
    const [recipePreview, setRecipePreview] = useState(null);
    const [workflowBusy, setWorkflowBusy] = useState(false);
    const [workflowAction, setWorkflowAction] = useState('');
    const [selectedImage, setSelectedImage] = useState(null);
    const [previewImage, setPreviewImage] = useState(null);
    const [imageValidationError, setImageValidationError] = useState('');
    const [editRequiresReconfirmation, setEditRequiresReconfirmation] = useState(false);
    const [workflowLanguage, setWorkflowLanguage] = useState(null);
    const fileInputRef = useRef(null);
    const currentLanguage = i18n.resolvedLanguage?.startsWith('en') ? 'en' : 'vi';
    const selectedDishType = dishTypes.find((type) => String(type.type_id) === String(formData.type_id));
    const isFixedPriceDishType = selectedDishType ? selectedDishType.supports_tiered_portions === false : false;
    const editingPublishedDish = Boolean(editMode && dishes.find((dish) => Number(dish.dish_id) === Number(selectedDishId))?.is_active);
    const selectedDish = dishes.find((dish) => Number(dish.dish_id) === Number(selectedDishId));
    const isDraftDish = Boolean(editMode && selectedDish && !selectedDish.has_published_recipe);

    // Phân biệt "bấm ra ngoài để đóng" với "kéo chọn text trong modal rồi lỡ thả chuột ra ngoài"
    const mouseDownOnBackdrop = useRef(false);

    useEffect(() => {
        fetchData();
    }, []);

    useEffect(() => {
        if (!isModalOpen || !selectedDishId) return;
        let live = true;
        setDraftLoading(true);
        adminAPI.dishes.latestRecipeDraft(selectedDishId).then((response) => {
            if (!live) return;
            const version = response.data?.data;
            setSavedDraftVersion(version?.version ?? null);
            if (version?.snapshot && editMode && (isEditing || !selectedDish?.has_published_recipe)) {
                const snapshot = version.snapshot;
                const snapshotIngredients = (snapshot.ingredients || []).map((row, index) => ({
                    ...row,
                    _quantityKey: row.ingredient_id || `draft-${index}`,
                    ingredient_id: row.ingredient_id ? Number(row.ingredient_id) : null,
                    name_vi: row.name_vi || '', name_en: row.name_en || '',
                    approval_status: row.approval_status || 'pending',
                    quantity_unit: row.quantity_unit || row.quantities?.unit || '',
                    quantity_category: row.quantity_category || '',
                    preparation_basis: row.preparation_basis || '',
                    yield_percent: row.yield_percent ?? null,
                }));
                const quantities = Object.fromEntries(snapshotIngredients.map((row) => [quantityKey(row), {
                    low: row.quantities?.low ?? '', standard: row.quantities?.standard ?? '', high: row.quantities?.high ?? '',
                }]));
                const recipeText = currentLanguage === 'en' ? snapshot.instructions_en : snapshot.instructions;
                setFormData((current) => ({ ...current,
                    dish_name: (currentLanguage === 'en' ? snapshot.dish_name_en : snapshot.dish_name) || current.dish_name,
                    type_id: snapshot.type_id || current.type_id, price: snapshot.price ?? current.price,
                    fixed_price: snapshot.price ?? current.fixed_price,
                    minimum_gross_margin_percent: snapshot.price_profile?.minimum_gross_margin_percent ?? current.minimum_gross_margin_percent,
                    tax_percent_included: snapshot.price_profile?.tax_percent_included ?? current.tax_percent_included,
                    fixed_cost_per_serving: snapshot.price_profile?.fixed_cost_per_serving ?? current.fixed_cost_per_serving,
                    price_group: snapshot.price_profile?.price_group || current.price_group,
                    price_options: snapshot.price_profile?.prices || current.price_options,
                    ingredients: (currentLanguage === 'en' ? snapshot.ingredients_text_en : snapshot.ingredients_text) || '',
                    recipe_instructions: recipeText || '' }));
                setPreviewImage(getImageUrl(snapshot.image_url));
                setEditRequiresReconfirmation(false);
                setConfirmedIngredients(snapshotIngredients);
                setDraftIngredients(snapshotIngredients);
                setRecipePreview({ recipe_instructions: recipeText || '', quantities });
                setWorkflowLanguage(currentLanguage);
            }
        }).catch(() => { if (live) setSavedDraftVersion(null); }).finally(() => { if (live) setDraftLoading(false); });
        return () => { live = false; };
    }, [isModalOpen, selectedDishId, isEditing, editMode]);

    const fetchData = async () => {
        try {
            setLoading(true);
            const [dishesRes, typesRes, statsRes, suggestionsRes] = await Promise.all([
                adminAPI.dishes.getAll(),
                dishAPI.getDishTypes(),
                adminAPI.ratings.getStats().catch(() => ({ data: { data: [] } })),
                adminDishSuggestionAPI.list().catch(() => ({ data: { data: [] } })),
            ]);
            setDishes(dishesRes.data);
            setDishTypes(typesRes.data);
            const statsMap = {};
            (statsRes.data?.data || []).forEach((s) => { statsMap[s.dish_id] = s; });
            setRatingStats(statsMap);
            setCustomerSuggestions(suggestionsRes.data?.data || []);
        } catch (err) {
            setAlertMessage(i18n.t("Lỗi tải danh sách thực đơn", { ns: 'legacy', keySeparator: false }));
            console.error(err);
        } finally {
            setLoading(false);
        }
    };

    const openCustomerSuggestion = async (suggestion) => {
        let jpegFile = null;
        try {
            const response = await adminDishSuggestionAPI.image(suggestion.id, suggestion.image_hash || suggestion.image_url);
            const blob = response.data;
            jpegFile = await convertImageToJpeg(new File([blob], 'customer-suggestion.jpg', { type: blob.type || 'image/jpeg' }));
        } catch {
            // A missing older proposal image can be replaced in the form.
        }
        const language = currentLanguage;
        const useOriginal = (suggestion.language || 'vi') === language;
        const useEnglishTranslation = !useOriginal && language === 'en';
        const ingredients = useOriginal ? suggestion.ingredients : useEnglishTranslation ? suggestion.ingredients_en : '';
        const ingredientDrafts = useOriginal ? suggestion.ingredient_drafts : useEnglishTranslation ? suggestion.ingredient_drafts_en : null;
        const instructions = (useOriginal ? suggestion.recipe_instructions : useEnglishTranslation ? suggestion.recipe_instructions_en : '') || '';
        handleOpenModal();
        setEditingSuggestionId(suggestion.id);
        setWorkflowLanguage(language);
        setFormData({
            dish_name: (useOriginal ? suggestion.dish_name : useEnglishTranslation ? suggestion.dish_name_en : '') || '',
            type_id: suggestion.type_id || dishTypes[0]?.type_id || '',
            price: 30000, fixed_price: 30000, price_group: 'medium', price_options: PRICE_GROUPS.medium,
            minimum_gross_margin_percent: 10, tax_percent_included: 0, fixed_cost_per_serving: 0,
            ingredients: ingredients || '', recipe_instructions: instructions,
        });
        setDraftIngredients(ingredientDrafts ?? (ingredients || '').split(',').map(name => name.trim()).filter(Boolean)
            .map(name => ({ [language === 'en' ? 'name_en' : 'name_vi']: name, role: 'required_replaceable' })));
        setRecipePreview({ recipe_instructions: instructions, quantities: {} });
        if (jpegFile) {
            setSelectedImage(jpegFile);
            setPreviewImage(URL.createObjectURL(jpegFile));
        }
    };

    // ===== Xem đánh giá của 1 món (10 cái/lần) =====
    const loadReviews = async (dishId, page) => {
        setReviewLoading(true);
        try {
            const res = await adminAPI.ratings.getByDish(dishId, page);
            const d = res.data;
            setReviewSummary({ review_count: d.review_count, avg_rating: d.avg_rating });
            setReviewList((prev) => (page === 1 ? d.reviews : [...prev, ...d.reviews]));
            setReviewPage(page);
            setReviewHasMore(Boolean(d.has_more));
        } catch (err) {
            setAlertMessage(i18n.t("Lỗi tải đánh giá của món", { ns: 'legacy', keySeparator: false }));
            console.error(err);
        } finally {
            setReviewLoading(false);
        }
    };

    // Chọn món mới thì xóa dữ liệu cũ rồi tải trang 1
    useEffect(() => {
        if (!reviewDish) return;
        setReviewList([]);
        setReviewSummary(null);
        setReviewHasMore(false);
        loadReviews(reviewDish.dish_id, 1);
    }, [reviewDish]);

    // created_at từ backend dạng "2026-10-21 09:20:18" nên đổi dấu cách thành "T" cho mọi trình duyệt đọc được
    const formatReviewDate = (value) => {
        if (!value) return '';
        const d = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN');
    };

    // ===== Lọc tại trình duyệt =====
    const isFiltered = typeFilter !== '' || statusFilter !== 'all' || search.trim() !== '';

    const visibleDishes = dishes.filter((dish) => {
        if (typeFilter !== '' && String(dish.type_id) !== String(typeFilter)) return false;
        if (['available', 'unpublished', 'hidden', 'out_of_stock'].includes(statusFilter)
            && getDishMenuStatus(dish) !== statusFilter) return false;
        if (statusFilter === 'bestseller' && !dish.is_bestseller) return false;
        if (!matchesDishSearch(dish, search)) return false;
        return true;
    });

    const getTypeName = (typeId) =>
        i18n.t(dishTypes.find((t) => t.type_id === typeId)?.type_name || 'Khác', { ns: 'legacy', keySeparator: false });

    const getRecipeSteps = (instructions) => String(instructions || '')
        .split(/\r?\n/)
        .map((step) => step.trim().replace(/^\d+[.)]\s*/, ''))
        .filter(Boolean);

    const isDishFormComplete = () => {
        const language = workflowLanguage || currentLanguage;
        const priceOptions = formData.price_options || PRICE_GROUPS[formData.price_group];

        if (!formData.dish_name.trim() || !formData.type_id || (!selectedImage && (!previewImage || selectedDish?.image_url === '00.jpg' && !isDraftDish))
            || !confirmedIngredients.length || !String(recipePreview?.recipe_instructions || '').trim()
            || editRequiresReconfirmation) return false;

        if (isFixedPriceDishType) {
            if (![15000, 30000, 40000].includes(Number(formData.fixed_price ?? formData.price))) return false;
        } else if (!PRICE_GROUPS[formData.price_group] || !recipePreview?.quantities) return false;

        if (!isFixedPriceDishType) {
            const expectedPrices = PRICE_GROUPS[formData.price_group];
            if (!['low', 'standard', 'high'].every((tier) => Number(priceOptions?.[tier]) === expectedPrices[tier])) return false;
        }

        if (!isFixedPriceDishType && (
            !Number.isFinite(Number(formData.minimum_gross_margin_percent)) || Number(formData.minimum_gross_margin_percent) < 5 || Number(formData.minimum_gross_margin_percent) > 20
            || !Number.isFinite(Number(formData.tax_percent_included)) || Number(formData.tax_percent_included) < 0 || Number(formData.tax_percent_included) > 10
            || !validFixedCost(formData.fixed_cost_per_serving, confirmedIngredients.some(item => (item.quantity_category || classifyIngredient(item)) === 'fixed'))
        )) return false;

        const ingredientRowsValid = confirmedIngredients.every((item) => {
            const name = String(item[language === 'en' ? 'name_en' : 'name_vi'] || item.name || item.ingredient_name || item.ingredient_name_vi || '').trim();
            return Boolean(item.ingredient_id && name && ['required_replaceable', 'required_fixed', 'optional'].includes(item.role)
                && item.approval_status === 'approved' && usesMeasuredStock(item));
        });
        if (!ingredientRowsValid) return false;

        return confirmedIngredients.every((item) => {
            const quantities = recipePreview.quantities?.[item.ingredient_id];
            if (!quantities) return false;
            const values = ['low', 'standard', 'high'].map((tier) => Number(quantities[tier]));
            if (!values.every((value) => Number.isFinite(value) && value > 0)
                || values[0] > values[1] || values[1] > values[2]) return false;
            return !isFixedPriceDishType && (item.quantity_category || classifyIngredient(item)) !== 'fixed'
                ? true : values[0] === values[1] && values[1] === values[2];
        });
    };

    const recipeBudgetPricing = {
        price_group: isFixedPriceDishType ? 'fixed' : formData.price_group,
        prices: isFixedPriceDishType ? Object.fromEntries(['low','standard','high'].map(tier => [tier, Number(formData.fixed_price ?? formData.price) || null])) : formData.price_options || PRICE_GROUPS[formData.price_group] || {},
        minimum_gross_margin_percent: formData.minimum_gross_margin_percent === '' ? null : Number(formData.minimum_gross_margin_percent),
        tax_percent_included: formData.tax_percent_included === '' ? null : Number(formData.tax_percent_included),
        fixed_cost_per_serving: formData.fixed_cost_per_serving === '' ? null : Number(formData.fixed_cost_per_serving),
    };

    const isRecipeDraftComplete = () => Boolean(formData.dish_name.trim() && formData.type_id
        && draftIngredients.length && String(recipePreview?.recipe_instructions ?? '').trim()
        && draftIngredients.every(item => ingredientNameForLanguage(item, workflowLanguage || currentLanguage) && usesMeasuredStock(item))
        && hasCompleteRecipeQuantities(draftIngredients, recipePreview?.quantities || {}, isFixedPriceDishType));

    // Thống kê trên toàn bộ món (không đổi theo bộ lọc)
    const totalDishes = dishes.length;
    const availableDishes = dishes.filter((d) => getDishMenuStatus(d) === 'available').length;
    const unpublishedDishes = dishes.filter((d) => getDishMenuStatus(d) === 'unpublished').length;
    const hiddenDishes = dishes.filter((d) => getDishMenuStatus(d) === 'hidden').length;
    const outOfStockDishes = dishes.filter((d) => getDishMenuStatus(d) === 'out_of_stock').length;
    const bestsellerDishes = dishes.filter((d) => d.is_bestseller).length;

    // ===== Thêm / xem / sửa =====
    const handleOpenModal = (dish = null) => {
        setEditingSuggestionId(null);
        setSavedDraftVersion(null);
        if (dish) {
            const english = i18n.resolvedLanguage?.startsWith('en');
            const savedIngredients = savedIngredientRows(dish);
            const savedQuantities = Object.fromEntries((dish.recipe_measurements || []).map((row) => [Number(row.ingredient_id), { low: row.quantity_low, standard: row.quantity_standard, high: row.quantity_high }]));
            const savedPrices = dish.price_profile ? { low: Number(dish.price_profile.price_low), standard: Number(dish.price_profile.price_standard), high: Number(dish.price_profile.price_high) } : PRICE_GROUPS[Number(dish.price) <= 20000 ? 'small' : Number(dish.price) <= 40000 ? 'medium' : 'large'];
            const margin = Number(dish.price_profile?.minimum_gross_margin_percent ?? 10);
            const tax = Number(dish.price_profile?.tax_percent_included ?? 0);
            const variableCosts = Object.fromEntries(['low', 'standard', 'high'].map((tier) => [tier, savedIngredients.reduce((sum, ingredient) => {
                if ((ingredient.quantity_category || 'fixed') === 'fixed') return sum;
                const unitPrice = Number(ingredient.cost_per_unit || 0);
                return sum + Number(savedQuantities[ingredient.ingredient_id]?.[tier] || 0) * unitPrice;
            }, 0)]));
            const fixedCost = Number(dish.price_profile?.fixed_cost_per_serving || 0);
            const budgets = Object.fromEntries(['low', 'standard', 'high'].map((tier) => [tier, (savedPrices[tier] / (1 + tax / 100)) * (1 - margin / 100) - fixedCost]));
            setEditMode(true);
            setIsEditing(false);
            setSelectedDishId(dish.dish_id);
            setFormData({
                dish_name: english ? dish.dish_name_en || dish.dish_name : dish.dish_name,
                type_id: dish.type_id,
                price: dish.price,
                fixed_price: Number(dish.price),
                price_group: dish.price_profile?.price_group || (Number(dish.price) <= 20000 ? 'small' : Number(dish.price) <= 40000 ? 'medium' : 'large'),
                minimum_gross_margin_percent: dish.price_profile?.minimum_gross_margin_percent ?? 10,
                tax_percent_included: dish.price_profile?.tax_percent_included ?? 0,
                fixed_cost_per_serving: dish.price_profile?.fixed_cost_per_serving ?? 0,
                price_options: savedPrices,
                ingredients: (english ? dish.ingredients_en : dish.ingredients) || '',
                recipe_instructions: (english ? dish.recipe_instructions_en : dish.recipe_instructions) || '',
            });
            setPreviewImage(getImageUrl(dish.image_url));
            setDraftIngredients(savedIngredients);
            setConfirmedIngredients(savedIngredients);
            setRecipePreview(dish.recipe_measurements?.length ? { recipe_instructions: (english ? dish.recipe_instructions_en : dish.recipe_instructions) || '', quantities: savedQuantities, variable_costs: variableCosts, budgets } : null);
            setEditRequiresReconfirmation(false);
            setWorkflowLanguage(null);
        } else {
            setEditMode(false);
            setIsEditing(true);
            setSelectedDishId(null);
            setDraftIngredients([]);
            setConfirmedIngredients([]);
            setRecipePreview(null);
            setEditRequiresReconfirmation(false);
            setWorkflowLanguage(null);
            setFormData({
                dish_name: '',
                type_id: dishTypes.length > 0 ? dishTypes[0].type_id : '',
                price: 30000,
                fixed_price: 30000,
                price_group: 'medium',
                price_options: PRICE_GROUPS.medium,
                minimum_gross_margin_percent: 10,
                tax_percent_included: 0,
                fixed_cost_per_serving: 0,
                ingredients: '',
                recipe_instructions: '',
            });
            setPreviewImage(null);
        }
        setSelectedImage(null);
        setImageValidationError('');
        if (fileInputRef.current) fileInputRef.current.value = "";
        setDraftLoading(Boolean(dish));
        setIsModalOpen(true);
    };

    const handleCloseModal = async () => {
        if (busy || workflowBusy) return;
        setIsModalOpen(false);
    };

    const handleCancelEditing = async () => {
        const dish = dishes.find((item) => Number(item.dish_id) === Number(selectedDishId));
        if (dish) handleOpenModal(dish);
    };

    const handleFileChange = async (e) => {
        const file = e.target.files?.[0];
        if (!file) return;

        setImageValidationError('');
        if (!file.type.startsWith("image/")) {
            setImageValidationError('adminDish.errImageInvalid');
            e.target.value = "";
            return;
        }

        if (!isDraftDish) {
            setDraftIngredients([]);
            setConfirmedIngredients([]);
            setRecipePreview(null);
            if (!editingSuggestionId) setWorkflowLanguage(null);
            if (editMode) setEditRequiresReconfirmation(true);
        }
        setSelectedImage(null);
        try {
            const jpegFile = await convertImageToJpeg(file);
            setSelectedImage(jpegFile);
            const reader = new FileReader();
            reader.onload = (ev) => setPreviewImage(ev.target.result);
            reader.readAsDataURL(jpegFile);
        } catch (error) {
            console.error('Image conversion failed:', error);
            setPreviewImage(null);
            e.target.value = '';
            setImageValidationError('adminDish.errImageConvert');
        }
    };

    const handleSubmit = async (e) => {
        e.preventDefault();

        if (editingPublishedDish) {
            setAlertMessage('adminDish.publishedRecipeDraftOnly');
            return;
        }

        if (!editMode || isDraftDish) {
            await handleSaveRecipeDraft(true);
            return;
        }
        if (editMode && !isEditing) return;

        if (!editMode && !selectedImage) {
            setAlertMessage('adminDish.errNeedImage');
            return;
        }
        if (!editMode && (!confirmedIngredients.length || !recipePreview)) {
            setAlertMessage('adminDish.errNeedConfirm');
            return;
        }
        if (!recipePreview?.quantities || !confirmedIngredients.length) {
            setAlertMessage('adminDish.errNeedTieredRecipe');
            return;
        }
        if (editMode && editRequiresReconfirmation) {
            setAlertMessage('adminDish.errNeedReconfirm');
            return;
        }
        if (!isDishFormComplete()) {
            setAlertMessage('adminDish.completeFieldsBeforeSave');
            return;
        }

        setBusy(true);
        try {
            const data = new FormData();
            data.append('dish_name', formData.dish_name);
            data.append('type_id', formData.type_id);
            data.append('language', workflowLanguage || currentLanguage);
            const priceOptions = isFixedPriceDishType
                ? { low: Number(formData.fixed_price ?? formData.price), standard: Number(formData.fixed_price ?? formData.price), high: Number(formData.fixed_price ?? formData.price) }
                : (formData.price_options || PRICE_GROUPS[formData.price_group]);
            data.append('tiered_recipe', JSON.stringify(isFixedPriceDishType ? {
                mode: 'fixed', price: Number(formData.fixed_price ?? formData.price),
                stock_quantities: Object.fromEntries(confirmedIngredients.filter(usesMeasuredStock).map(item => [item.ingredient_id, recipePreview.quantities?.[item.ingredient_id]?.standard])),
            } : {
                price_group: formData.price_group,
                prices: priceOptions,
                minimum_gross_margin_percent: formData.minimum_gross_margin_percent,
                tax_percent_included: formData.tax_percent_included,
                fixed_cost_per_serving: formData.fixed_cost_per_serving,
                quantities: confirmedIngredients.map(item => ({
                    ...quantityPayload(item),
                    ...(quantityPayload(item).category === 'fixed' && { fixed_stock_quantity: Number(recipePreview.quantities?.[item.ingredient_id]?.standard) }),
                })),
                measurements: recipePreview.quantities,
                preview_token: null,
            }));

            if (editMode) {
                data.append('price', isFixedPriceDishType ? Number(formData.fixed_price ?? formData.price) : priceOptions.standard);
                if (confirmedIngredients.length && recipePreview) {
                    confirmedIngredients.forEach((ingredient, index) => {
                        data.append(`ingredients[${index}][ingredient_id]`, ingredient.ingredient_id);
                        data.append(`ingredients[${index}][name]`, ingredientNameForLanguage(ingredient, workflowLanguage || currentLanguage));
                        data.append(`ingredients[${index}][role]`, ingredient.role);
                    });
                    data.append('recipe_instructions', recipePreview.recipe_instructions);
                } else {
                    data.append('ingredients', formData.ingredients);
                    data.append('recipe_instructions', formData.recipe_instructions);
                }
            } else {
                data.append('price', isFixedPriceDishType ? Number(formData.fixed_price ?? formData.price) : priceOptions.standard);
                confirmedIngredients.forEach((ingredient, index) => {
                    data.append(`ingredients[${index}][ingredient_id]`, ingredient.ingredient_id);
                    data.append(`ingredients[${index}][name]`, ingredientNameForLanguage(ingredient, workflowLanguage || currentLanguage));
                    data.append(`ingredients[${index}][role]`, ingredient.role);
                });
                data.append('recipe_instructions', recipePreview.recipe_instructions);
            }

            if (selectedImage) {
                data.append('image', selectedImage);
            }

            if (editMode) {
                await adminAPI.dishes.update(selectedDishId, data);
                setAlertMessage('adminDish.updated');
                setIsEditing(false);
                setSelectedImage(null);
                setDraftIngredients([]);
                setConfirmedIngredients([]);
                setRecipePreview(null);
                setEditRequiresReconfirmation(false);
                setWorkflowLanguage(null);
                if (fileInputRef.current) fileInputRef.current.value = '';
                fetchData();
            } else {
                if (editingSuggestionId) {
                    data.append('suggestion_id', editingSuggestionId);
                }
                await adminAPI.dishes.create(data);
                setAlertMessage(editingSuggestionId ? 'dishCommunity.addedToMenu' : 'adminDish.created');
                setEditingSuggestionId(null);
                setIsModalOpen(false);
                setDraftIngredients([]);
                setConfirmedIngredients([]);
                setRecipePreview(null);
                setWorkflowLanguage(null);
                fetchData();
            }
        } catch (err) {
            console.error('Save dish error:', err.response?.data || err.message);
            const code = err.response?.data?.code;
            setAlertMessage(err.response?.data?.message || (
                code === 'dish_name_invalid' ? 'adminDish.nameInvalid'
                : code === 'dish_name_duplicate' ? 'adminDish.nameDuplicate'
                : code === 'translation_unavailable' ? 'adminDish.translationUnavailable'
                : 'adminDish.saveFailed'
            ));
        } finally {
            setBusy(false);
        }
    };

    const handleSaveRecipeDraft = async (createAfterSave = false) => {
        if (editingPublishedDish) {
            setAlertMessage('adminDish.publishedRecipeDraftOnly');
            return;
        }
        if (!formData.dish_name.trim() || !formData.type_id || draftIngredients.some(item => !ingredientNameForLanguage(item, workflowLanguage || currentLanguage))) {
            setAlertMessage('adminDish.draftNeedsDishAndIngredients');
            return;
        }
        if (createAfterSave && !isRecipeDraftComplete()) {
            const fixed = fixedQuantityMismatches(draftIngredients,recipePreview?.quantities || {},isFixedPriceDishType);
            setAlertMessage(fixed.length ? t('adminDish.fixedQuantitiesMismatch', {names: fixed.map(item => ingredientNameForLanguage(item,workflowLanguage || currentLanguage)).join(', ')}) : 'adminDish.draftNeedsCompleteRecipe');
            return;
        }
        setBusy(true);
        try {
            const english = (workflowLanguage || currentLanguage) === 'en';
            const rows = draftIngredients.map((item) => {
                const amounts = recipePreview?.quantities?.[quantityKey(item)] || {};
                return {
                    ingredient_id: item.ingredient_id ? Number(item.ingredient_id) : null, role: item.role || 'required_replaceable',
                    name_vi: item.name_vi || item.ingredient_name_vi || (!english ? item.name : '') || '', name_en: item.name_en || item.ingredient_name || (english ? item.name : '') || '',
                    approval_status: item.approval_status || 'pending',
                    quantity_category: item.quantity_category || classifyIngredient(item),
                    quantities: { unit: item.quantity_unit, is_variable: (item.quantity_category || classifyIngredient(item)) !== 'fixed', low: amounts.low || null, standard: amounts.standard || null, high: amounts.high || null },
                };
            });
            const draft = {
                ...(selectedDishId ? { dish_id: Number(selectedDishId) } : {}),
                language: english ? 'en' : 'vi',
                dish_name: formData.dish_name.trim(), dish_name_en: '',
                type_id: Number(formData.type_id), price: Number(isFixedPriceDishType ? (formData.fixed_price ?? formData.price) : (formData.price_options || PRICE_GROUPS[formData.price_group])?.standard),
                ...(previewImage && !selectedImage && { image_url: previewImage.split('/').pop() }),
                ingredients_text: english ? '' : draftIngredients.map((x) => ingredientNameForLanguage(x, 'vi')).join(', '),
                ingredients_text_en: english ? draftIngredients.map((x) => ingredientNameForLanguage(x, 'en')).join(', ') : '',
                instructions: english ? '' : (recipePreview?.recipe_instructions ?? formData.recipe_instructions ?? ''),
                instructions_en: english ? (recipePreview?.recipe_instructions ?? formData.recipe_instructions ?? '') : '',
                ingredients: rows,
                price_profile: { price_group: isFixedPriceDishType ? 'fixed' : formData.price_group,
                    prices: isFixedPriceDishType ? Object.fromEntries(['low', 'standard', 'high'].map(tier => [tier, Number(formData.fixed_price ?? formData.price)])) : formData.price_options || PRICE_GROUPS[formData.price_group],
                    minimum_gross_margin_percent: Number(formData.minimum_gross_margin_percent),
                    tax_percent_included: Number(formData.tax_percent_included), fixed_cost_per_serving: Number(formData.fixed_cost_per_serving) },
            };
            const draftForm = new FormData();
            draftForm.append('snapshot', JSON.stringify(draft));
            if (createAfterSave) draftForm.append('create_now', '1');
            if (!editMode && editingSuggestionId) draftForm.append('suggestion_id', editingSuggestionId);
            if (selectedImage) draftForm.append('image', selectedImage);
            const saved = await adminAPI.dishes.saveRecipeDraft(draftForm);
            if (createAfterSave) {
                setSavedDraftVersion(null);
                setIsModalOpen(false);
                setIsEditing(false);
                setAlertMessage('adminDish.createdHidden');
                await fetchData();
                return;
            }
            if (!editMode) {
                setSelectedDishId(saved.data.dish_id);
                setEditMode(true);
                setIsEditing(false);
                setEditingSuggestionId(null);
            }
            setSavedDraftVersion(saved.data.version);
            setIsEditing(false);
            setConfirmedIngredients((previous) => previous.map(({ created_in_confirmation, ...item }) => item));
            setDraftIngredients((previous) => previous.map(({ created_in_confirmation, ...item }) => item));
            setAlertMessage('adminDish.draftSaved');
            await fetchData();
        } catch (error) {
            setAlertMessage(Object.values(error.response?.data?.errors || {}).flat().join('\n') || error.response?.data?.message || 'adminDish.saveFailed');
        } finally { setBusy(false); }
    };

    const handlePublishRecipeDraft = async () => {
        if (!selectedDishId || !savedDraftVersion) return;
        setBusy(true);
        try {
            await adminAPI.dishes.publishRecipeDraft(selectedDishId, savedDraftVersion);
            setSavedDraftVersion(null);
            setIsModalOpen(false);
            setIsEditing(false);
            setAlertMessage('adminDish.createdHidden');
            fetchData();
        } catch (error) {
            setAlertMessage(Object.values(error.response?.data?.errors || {}).flat().join('\n') || error.response?.data?.message || 'adminDish.publishDraftBlocked');
        } finally { setBusy(false); }
    };

    const handleAnalyzeIngredients = async () => {
        setImageValidationError('');
        if (!formData.dish_name.trim() || (!selectedImage && !editMode)) {
            setImageValidationError('adminDish.errNeedNameAndImage');
            return;
        }
        setWorkflowBusy(true);
        setWorkflowAction('analyze');
        try {
            const payload = new FormData();
            payload.append('dish_name', formData.dish_name.trim());
            const sourceLanguage = workflowLanguage || currentLanguage;
            payload.append('language', sourceLanguage);
            if (editMode) payload.append('dish_id', selectedDishId);
            if (selectedImage) payload.append('image', selectedImage);
            const response = await adminAPI.dishes.analyzeIngredients(payload);
            setWorkflowLanguage(sourceLanguage);
            const rows = (response.data.ingredients || []).map((row, index) => ({ ...row, _quantityKey: row.ingredient_id || `draft-${index}` }));
            const unchanged = sameRecipeIngredients(rows, draftIngredients);
            setDraftIngredients(rows);
            setConfirmedIngredients([]);
            setRecipePreview(current => current ? {
                ...current,
                recipe_instructions: unchanged ? current.recipe_instructions : '',
                quantities: mergeRecipeQuantities(rows, draftIngredients, current.quantities, {}, isFixedPriceDishType),
            } : null);
            if (editMode) setEditRequiresReconfirmation(true);
        } catch (err) {
            if (err.response?.data?.code === 'dish_name_invalid') {
                setImageValidationError('adminDish.nameInvalid');
            } else if (err.response?.data?.code === 'dish_input_rejected') {
                setImageValidationError('adminDish.imageRejected');
            } else {
                setImageValidationError(err.response?.status === 503 ? 'adminDish.aiUnavailable' : 'adminDish.analyzeFailed');
            }
        } finally {
            setWorkflowBusy(false);
            setWorkflowAction('');
        }
    };

    const handleConfirmIngredients = async () => {
        if (!draftIngredients.length) return;
        if (draftIngredients.some(item => !String(item[(workflowLanguage || currentLanguage) === 'en' ? 'name_en' : 'name_vi'] || '').trim())) {
            setAlertMessage('adminDish.emptyIngredient'); return;
        }
        setWorkflowBusy(true);
        setWorkflowAction('confirm');
        try {
            const response = await adminAPI.dishes.confirmIngredients(
                draftIngredients.map(item => ({
                    ingredient_id: item.ingredient_id, name_vi: item.name_vi, name_en: item.name_en,
                    role: item.role, quantity_category: item.quantity_category || classifyIngredient(item),
                })),
                editMode ? selectedDishId : null,
                workflowLanguage || currentLanguage,
            );
            const preparedIngredients = (response.data.ingredients || []).map((resolved, index) => {
                const submitted = draftIngredients.find(candidate => matchesRecipeIngredient(candidate, resolved)) || draftIngredients[index] || {};
                return {
                    ...submitted, ...resolved,
                    _quantityKey: resolved.ingredient_id || `draft-${index}`,
                    role: submitted.role ?? resolved.role,
                    quantity_unit: resolved.stock_quantity_unit || resolved.quantity_unit || submitted.quantity_unit || '',
                    quantity_category: submitted.quantity_category ?? resolved.quantity_category ?? classifyIngredient({ ...submitted, ...resolved }),
                };
            });
            const quantities = mergeRecipeQuantities(preparedIngredients, draftIngredients, recipePreview?.quantities, {}, isFixedPriceDishType);
            const existingRecipe = recipePreview?.recipe_instructions ?? '';
            setConfirmedIngredients(preparedIngredients);
            setDraftIngredients(preparedIngredients);
            // Always keep a usable manual editor, including when AI or inventory is unavailable.
            setRecipePreview(current => ({
                ...current,
                recipe_instructions: current?.recipe_instructions ?? existingRecipe,
                quantities: mergeRecipeQuantities(preparedIngredients, draftIngredients, current?.quantities, {}, isFixedPriceDishType),
            }));
            if (preparedIngredients.some(item => !item.ingredient_id || item.approval_status !== 'approved' || !usesMeasuredStock(item))) {
                setAlertMessage('adminDish.ingredientMissingFromStock');
                return;
            }
            setEditRequiresReconfirmation(false);
            if (existingRecipe.trim() && hasCompleteRecipeQuantities(preparedIngredients, quantities, isFixedPriceDishType)) return;

            const recipeResponse = await adminAPI.dishes.previewTieredRecipe({
                pricing: recipeBudgetPricing,
                dish_id: editMode ? selectedDishId : undefined,
                type_id: Number(formData.type_id), dish_name: formData.dish_name.trim(),
                language: workflowLanguage || currentLanguage,
                ingredients: preparedIngredients.map(ingredient => ({
                    ingredient_id: ingredient.ingredient_id,
                    name: ingredientNameForLanguage(ingredient, workflowLanguage || currentLanguage),
                    quantity_category: ingredient.quantity_category || classifyIngredient(ingredient),
                })),
            });
            setRecipePreview(current => ({
                recipe_instructions: current?.recipe_instructions?.trim() ? current.recipe_instructions : recipeResponse.data.recipe_instructions || '',
                quantities: mergeRecipeQuantities(preparedIngredients, preparedIngredients, current?.quantities ?? quantities, recipeResponse.data.quantity_suggestions, isFixedPriceDishType),
                quantity_message: recipeResponse.data.quantity_message,
                quantity_suggestions_status: recipeResponse.data.quantity_suggestions_status,
            }));
            if (recipeResponse.data.budget_error) {
                setBudgetExceededTiers(Object.entries(recipeResponse.data.budget_report?.tiers || {}).filter(([, row]) => row.status === 'exceeded').map(([tier]) => tier));
                setAlertMessage('adminDish.quantityBudgetExceeded');
            } else if (recipeResponse.data.recipe_status === 'manual_required' || recipeResponse.data.quantity_suggestions_status === 'manual_required') {
                setAlertMessage('adminDish.aiRecipeUnavailable');
            }
        } catch (err) {
            setAlertMessage(err.response?.data?.message || (err.response?.status === 503 ? 'adminDish.aiUnavailable' : 'adminDish.confirmFailed'));
        } finally {
            setWorkflowBusy(false);
            setWorkflowAction('');
        }
    };

    const changeDraftIngredients = (update) => {
        setDraftIngredients(update);
        setConfirmedIngredients([]);
        setRecipePreview(null);
        if (editMode) setEditRequiresReconfirmation(true);
    };
    const updateDraftIngredient = (index, field, value) => {
        if (field === 'quantity_unit' && !draftIngredients[index]?.stock_quantity_unit) {
            const update = current => current.map((item, itemIndex) => itemIndex === index ? { ...item, quantity_unit: value } : item);
            setDraftIngredients(update);
            setConfirmedIngredients(update);
            return;
        }
        if (field === 'quantity_category') {
            const updated = draftIngredients.map((item, itemIndex) => itemIndex === index ? { ...item, quantity_category: value } : item);
            setDraftIngredients(updated);
            setConfirmedIngredients(current => current.map((item, itemIndex) => itemIndex === index ? { ...item, quantity_category: value } : item));
            setRecipePreview(current => current ? { ...current, quantities: mergeRecipeQuantities(updated, draftIngredients, current.quantities, {}, isFixedPriceDishType) } : current);
            return;
        }
        if (['quantity_category', 'quantity_unit', 'cost_per_unit', 'quantity_step', 'minimum_quantity', 'maximum_quantity', 'fixed_stock_quantity'].includes(field)) {
            const update = current => current.map((ingredient, itemIndex) => {
                if (itemIndex !== index) return ingredient;
                const next = { ...ingredient, [field]: value };
                if (field === 'cost_per_unit') {
                }
                if (field === 'quantity_unit') {
                    const previousUnit = ingredient.quantity_unit || 'g';
                    if (Number(next.cost_per_unit) > 0 && previousUnit !== value) {
                        if (previousUnit === 'g' && value === 'kg') next.cost_per_unit = Number((Number(next.cost_per_unit) * 1000).toFixed(4));
                        else if (previousUnit === 'kg' && value === 'g') next.cost_per_unit = Number((Number(next.cost_per_unit) / 1000).toFixed(4));
                        else {
                            next.cost_per_unit = '';
                        }
                    }
                    next.quantity_step = defaultQuantityStep(next.quantity_category || classifyIngredient(next), value);
                }
                if (field === 'quantity_category' && value !== 'fixed') next.quantity_step = defaultQuantityStep(value, next.quantity_unit || 'g');
                return next;
            });
            setDraftIngredients(update);
            setConfirmedIngredients(update);
            setRecipePreview(null);
            return;
        }
        if (field === 'name_vi' || field === 'name_en') {
            changeDraftIngredients(current => current.map((ingredient, itemIndex) => itemIndex === index ? {
                ...ingredient,
                [field]: value,
                ingredient_id: null,
                stock_settings_locked: false,
                stock_quantity_unit: undefined,
                quantity_category: undefined,
                quantity_unit: undefined,
                quantity_step: undefined,
                fixed_stock_quantity: '',
                cost_per_unit: '',
                minimum_quantity: '',
                maximum_quantity: '',
            } : ingredient));
            return;
        }
        changeDraftIngredients(current => current.map((ingredient, itemIndex) => itemIndex === index ? { ...ingredient, [field]: value } : ingredient));
    };
    const addDraftIngredient = () => {
        if (draftIngredients.length >= 40) return;
        setWorkflowLanguage(workflowLanguage || currentLanguage);
        changeDraftIngredients(current => [...current, { ingredient_id: null, name: '', name_vi: '', name_en: '', role: 'required_replaceable' }]);
    };
    const removeDraftIngredient = index => changeDraftIngredients(current => current.filter((_, itemIndex) => itemIndex !== index));

    const handleToggleStatus = (dish) => {
        if (!dish.has_published_recipe) { setAlertMessage('adminDish.draftActionBlocked'); return; }
        setConfirmState({
            key: dish.is_active ? 'adminDish.confirmHide' : 'adminDish.confirmShow',
            dish,
            onConfirm: async () => {
                setConfirmState(null);
                try {
                    await adminAPI.dishes.toggleStatus(dish.dish_id);
                    setAlertMessage(dish.is_active ? 'adminDish.hidden' : 'adminDish.shown');
                    fetchData();
                } catch (err) {
                    console.error('Toggle dish status error:', err.response?.data || err.message);
                    setAlertMessage('adminDish.statusUpdateFailed');
                }
            },
        });
    };

    const handleDelete = (id) => {
        if (dishes.find(dish => Number(dish.dish_id) === Number(id))?.is_active) { setAlertMessage('adminDish.hideBeforeDelete'); return; }
        if (!dishes.find(dish => Number(dish.dish_id) === Number(id))?.has_published_recipe) { setAlertMessage('adminDish.draftActionBlocked'); return; }
        setConfirmState({
            key: 'adminDish.confirmDelete',
            onConfirm: async () => {
                setConfirmState(null);
                try {
                    await adminAPI.dishes.delete(id);
                    setAlertMessage('adminDish.deleted');
                    fetchData();
                } catch (err) {
                    console.error('Delete dish error:', err.response?.status, err.response?.data || err.message);
                    const code = err.response?.data?.code;
                    const errorKeys = {
                        dish_must_be_hidden: 'adminDish.hideBeforeDelete',
                        dish_not_found: 'adminDish.deleteNotFound',
                        dish_has_orders: 'adminDish.deleteHasOrders',
                        dish_has_open_orders: 'adminDish.deleteHasOrders',
                        dish_referenced: 'adminDish.deleteReferenced',
                        dish_delete_failed: 'adminDish.deleteFailed',
                    };
                    setAlertMessage(errorKeys[code] || 'adminDish.deleteFailed');
                }
            },
        });
    };

    const handleBackdropMouseDown = (e) => {
        mouseDownOnBackdrop.current = e.target === e.currentTarget;
    };

    const handleBackdropMouseUp = (e) => {
        if (mouseDownOnBackdrop.current && e.target === e.currentTarget) {
            handleCloseModal();
        }
        mouseDownOnBackdrop.current = false;
    };

    const chipClass = (active) =>
        `whitespace-nowrap px-3 py-1.5 rounded text-sm font-medium transition ${active
            ? 'bg-red-600 text-white'
            : 'bg-white border border-gray-300 text-gray-700 hover:bg-gray-50'}`;

    const statusBadge = (dish) => {
        const status = getDishMenuStatus(dish);
        const styles = {
            available: 'bg-green-100 text-green-700',
            unpublished: 'bg-orange-100 text-orange-700',
            hidden: 'bg-gray-200 text-gray-700',
            out_of_stock: 'bg-red-100 text-red-700',
        };
        const labels = {
            available: 'adminDish.statusAvailable', unpublished: 'adminDish.statusUnpublished',
            hidden: 'adminDish.statusHidden', out_of_stock: 'adminDish.statusOutOfStock',
        };
        return <span className={`inline-block max-w-full whitespace-normal text-balance rounded px-2 py-1 text-center text-xs font-semibold ${styles[status]}`}>{t(labels[status])}</span>;
    };

    return (
        <AdminPageShell
            title={i18n.t("Quản lý thực đơn", { ns: 'legacy', keySeparator: false })}
            actions={
                <button
                    onClick={() => handleOpenModal()}
                    className="bg-red-600 hover:bg-red-700 text-white font-bold py-2 px-4 rounded transition-colors"
                >{i18n.t("+ Thêm món ăn", { ns: 'legacy', keySeparator: false }) + " "}</button>
            }
        >
            {customerSuggestions.length > 0 && <section className="mb-5 rounded-xl border border-yellow-200 bg-yellow-50 p-4 dark:border-amber-900 dark:bg-amber-950/30">
                <h2 className="mb-3 text-lg font-bold text-gray-900 dark:text-gray-100">{i18n.t('dishCommunity.adminSuggestions')}</h2>
                <div className="space-y-3">{customerSuggestions.map(suggestion => <CustomerSuggestionCard key={suggestion.id} suggestion={suggestion} dishTypes={dishTypes} onEdit={() => openCustomerSuggestion(suggestion)} />)}</div>
            </section>}
            {/* Thống kê: một hàng */}
            <div className="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <StatCard label={t('adminDish.statusTotal')} value={totalDishes} icon="fa-utensils" tone="red" />
                <StatCard label={t('adminDish.statusAvailable')} value={availableDishes} icon="fa-check" tone="green" />
                <StatCard label={t('adminDish.statusUnpublished')} value={unpublishedDishes} icon="fa-file-circle-exclamation" tone="orange" />
                <StatCard label={t('adminDish.statusHidden')} value={hiddenDishes} icon="fa-eye-slash" tone="gray" />
                <StatCard label={t('adminDish.statusOutOfStock')} value={outOfStockDishes} icon="fa-box-open" tone="red" />
                <StatCard label={t('adminDish.statusFilterBestseller')} value={bestsellerDishes} icon="fa-star" tone="yellow" />
            </div>

            {/* Thanh công cụ: chip loại món + tìm kiếm + trạng thái + chế độ xem */}
            <div className="mb-4 bg-white rounded-xl border border-gray-100 shadow-sm p-3 space-y-3">
                <div className="flex gap-2 overflow-x-auto w-0 min-w-full">
                    <button onClick={() => setTypeFilter('')} className={chipClass(typeFilter === '')}>{i18n.t("Tất cả loại", { ns: 'legacy', keySeparator: false }) + " "}</button>
                    {dishTypes.map((type) => (
                        <button
                            key={type.type_id}
                            onClick={() => setTypeFilter(type.type_id)}
                            className={chipClass(String(typeFilter) === String(type.type_id))}
                        >
                            {i18n.t(type.type_name, { ns: 'legacy', keySeparator: false })}
                        </button>
                    ))}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative flex-1 min-w-[220px]">
                        <i className="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                        <input
                            type="text"
                            maxLength={50} value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={i18n.t("Tìm theo tên món...", { ns: 'legacy', keySeparator: false })}
                            className="w-full pl-9 pr-3 py-2 text-sm border border-gray-300 rounded focus:outline-none focus:border-red-600"
                        />
                    </div>
                    <select
                        value={statusFilter}
                        onChange={(e) => setStatusFilter(e.target.value)}
                        className="px-3 py-2 text-sm border border-gray-300 rounded bg-white focus:outline-none focus:border-red-600"
                    >
                        {STATUS_FILTERS.map((s) => (
                            <option key={s.id} value={s.id}>{t(s.key)}</option>
                        ))}
                    </select>
                    <div className="inline-flex rounded-lg border-2 border-red-600 overflow-hidden bg-white">
                        {[['table', 'fa-table-list', i18n.t("Bảng", { ns: 'legacy', keySeparator: false })], ['grid', 'fa-table-cells-large', i18n.t("Lưới", { ns: 'legacy', keySeparator: false })], ['rating', 'fa-star', i18n.t("Đánh giá", { ns: 'legacy', keySeparator: false })]].map(([mode, icon, text]) => (
                            <button
                                key={mode}
                                onClick={() => setViewMode(mode)}
                                className={`px-3 py-1.5 text-sm font-bold transition ${viewMode === mode ? 'bg-red-600 text-white' : 'bg-white text-red-600 hover:bg-red-50'}`}
                            >
                                <i className={`fas ${icon} mr-1`}></i>{text}
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            {/* Danh sách */}
            <div className="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
                <div className="px-4 py-3 border-b flex flex-wrap items-center justify-between gap-2">
                    <span className="font-semibold text-gray-800">{i18n.t("Danh sách món ăn (", { ns: 'legacy', keySeparator: false })}{visibleDishes.length}{isFiltered ? ` / ${dishes.length}` : ''})
                    </span>

                </div>

                {loading ? (
                    <TableLoading />
                ) : visibleDishes.length === 0 ? (
                    <p className="py-8 text-center text-gray-500">{i18n.t(typeFilter !== '' ? "Không có món ăn thuộc loại này" : "Không có món ăn nào phù hợp", { ns: 'legacy', keySeparator: false })}</p>
                ) : viewMode === 'rating' ? (
                    <div className="p-4 grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-4">
                        {visibleDishes.map((dish) => {
                            const stat = ratingStats[dish.dish_id];
                            return (
                                <button
                                    type="button"
                                    onClick={() => setReviewDish(dish)}
                                    key={dish.dish_id}
                                    className={`text-left hover:border-red-600 focus-visible:ring-2 focus-visible:ring-red-600 bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm flex flex-col ${!dish.is_active ? 'opacity-60' : ''}`}
                                >
                                    {dish.image_url ? <img src={getImageUrl(dish.image_url)} alt={translateDishName(dish)} className="w-full h-36 object-cover" /> : <span className="flex min-h-12 items-center justify-center p-2 text-xs text-gray-500">{t('adminDish.draftNoImage')}</span>}
                                    <div className="p-3 flex flex-col flex-1">
                                        <p className="min-h-[2.75rem] font-semibold text-gray-800 leading-snug line-clamp-2">{translateDishName(dish)}</p>
                                        {stat ? (
                                            <p className="mt-auto pt-2 text-sm text-gray-700">
                                                <span className="text-yellow-500">★</span>{' '}
                                                <span className="font-bold">{Number(stat.avg_rating).toFixed(1)}</span>
                                                <span className="text-gray-500"> / 5 ({stat.review_count}{" " + i18n.t("đánh giá)", { ns: 'legacy', keySeparator: false })}</span>
                                            </p>
                                        ) : (
                                            <p className="mt-auto pt-2 text-sm text-gray-400">{i18n.t("Chưa có đánh giá", { ns: 'legacy', keySeparator: false })}</p>
                                        )}
                                    </div>
                                </button>
                            );
                        })}
                    </div>
                ) : viewMode === 'table' ? (
                    <div className="max-w-[1320px] overflow-x-auto">
                        <table className="admin-menu-dish-table w-full min-w-[1000px] table-fixed text-sm text-left">
                            <colgroup>
                                {[3, 8, 22, 16, 9, 7, 10, 25].map((width, index) => <col key={index} style={{ width: `${width}%` }} />)}
                            </colgroup>
                            <thead className="bg-red-600 text-white uppercase text-xs">
                                <tr>
                                    <th className="pl-2.5 pr-0 py-2.5 text-left">STT</th>
                                    <th className="px-2 py-2.5">{i18n.t("Hình ảnh", { ns: 'legacy', keySeparator: false })}</th>
                                    <th className="px-3 py-2.5">{i18n.t("Tên món", { ns: 'legacy', keySeparator: false })}</th>
                                    <th className="px-3 py-2.5">{i18n.t("Loại", { ns: 'legacy', keySeparator: false })}</th>
                                    <th className="px-1 py-2.5 text-center">{i18n.t("Giá tiền", { ns: 'legacy', keySeparator: false })}</th>
                                    <th className="px-1 py-2.5 text-center">Bestseller</th>
                                    <th className="px-1 py-2.5 text-center">{i18n.t("Trạng thái", { ns: 'legacy', keySeparator: false })}</th>
                                    <th className="px-1 py-2.5 text-center">{i18n.t("Thao tác", { ns: 'legacy', keySeparator: false })}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {visibleDishes.map((dish, rowIndex) => (
                                    <tr key={dish.dish_id} className={`border-b last:border-b-0 hover:bg-gray-50 ${!dish.is_active ? 'opacity-50' : ''}`}>
                                        <td className="pl-2.5 pr-0 py-2 text-left text-gray-500">{rowIndex + 1}</td>
                                        <td className="px-2 py-2">
                                            {dish.image_url ? <img src={getImageUrl(dish.image_url)} alt={translateDishName(dish)} className="w-12 h-12 object-cover rounded shadow-sm" /> : <span className="flex min-h-12 items-center justify-center p-2 text-xs text-gray-500">{t('adminDish.draftNoImage')}</span>}
                                        </td>
                                        <td className="px-3 py-2 font-semibold whitespace-normal break-words leading-snug" title={translateDishName(dish)}>{translateDishName(dish)}</td>
                                        <td className="px-3 py-2">
                                            <Badge variant="info">{getTypeName(dish.type_id)}</Badge>
                                        </td>
                                        <td className="px-1 py-2 text-center font-bold text-red-600">
                                            {formatMenuCurrency(dish.price, currentLanguage)}</td>
                                        <td className="px-1 py-2 text-center">
                                            {dish.is_bestseller ? <span className="text-yellow-500 text-lg">⭐</span> : ''}
                                        </td>
                                        <td className="px-1 py-2 text-center">{statusBadge(dish)}</td>
                                        <td className="px-1 py-2 text-center whitespace-nowrap space-x-2">
                                            <button type="button" onClick={() => setStockDish(dish)} className="text-blue-600 hover:text-blue-800 font-medium">{t('adminDish.viewStock')}</button>
                                            <button
                                                onClick={() => handleOpenModal(dish)}
                                                className="text-blue-600 hover:text-blue-800 font-medium"
                                            >{i18n.t("Chi tiết", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                            <button
                                                onClick={() => handleToggleStatus(dish)} disabled={!dish.has_published_recipe} title={!dish.has_published_recipe ? t('adminDish.draftActionBlocked') : undefined}
                                                className={`disabled:cursor-not-allowed disabled:opacity-40 ${dish.is_active ? "text-orange-600 hover:text-orange-800 font-medium" : "text-green-600 hover:text-green-800 font-medium"}`}
                                            >
                                                {dish.is_active ? i18n.t("Ẩn", { ns: 'legacy', keySeparator: false }) : i18n.t("Hiện", { ns: 'legacy', keySeparator: false })}
                                            </button>
                                            <button
                                                onClick={() => handleDelete(dish.dish_id)} disabled={!dish.has_published_recipe} title={!dish.has_published_recipe ? t('adminDish.draftActionBlocked') : undefined}
                                                className="text-red-600 hover:text-red-800 font-medium disabled:cursor-not-allowed disabled:opacity-40"
                                            >{i18n.t("Xóa", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <div className="p-4 grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-4">
                        {visibleDishes.map((dish, rowIndex) => (
                            <div
                                key={dish.dish_id}
                                className={`bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm flex flex-col ${!dish.is_active ? 'opacity-60' : ''}`}
                            >
                                <div className="relative">
                                    {dish.image_url ? <img src={getImageUrl(dish.image_url)} alt={translateDishName(dish)} className="w-full h-36 object-cover" /> : <span className="flex min-h-12 items-center justify-center p-2 text-xs text-gray-500">{t('adminDish.draftNoImage')}</span>}
                                    <span className="absolute top-2 left-2 bg-black/60 text-white text-xs font-bold px-2 py-0.5 rounded">
                                        #{rowIndex + 1}
                                    </span>
                                    <div className="absolute top-2 right-2 flex flex-col items-end gap-1">
                                        {dish.is_bestseller && (
                                            <span className="bg-yellow-400 text-yellow-900 text-xs font-bold px-2 py-0.5 rounded">{i18n.t("⭐ Bestseller", { ns: 'legacy', keySeparator: false })}</span>
                                        )}
                                        {statusBadge(dish)}
                                    </div>
                                </div>
                                <div className="p-3 flex flex-col flex-1">
                                    <p className="min-h-[2.75rem] font-semibold text-gray-800 leading-snug line-clamp-2">{translateDishName(dish)}</p>
                                    <div className="mt-auto">
                                        <div className="mt-1">
                                            <Badge variant="info">{getTypeName(dish.type_id)}</Badge>
                                        </div>
                                        <p className="mt-2 font-bold text-red-600">{formatMenuCurrency(dish.price, currentLanguage)}</p>
                                    </div>
                                    <div className="pt-3 flex flex-wrap justify-between gap-x-3 gap-y-1 text-sm">
                                        <button type="button" onClick={() => setStockDish(dish)} className="min-h-11 text-blue-600 hover:text-blue-800 font-medium">{t('adminDish.viewStock')}</button>
                                        <button onClick={() => handleOpenModal(dish)} className="text-blue-600 hover:text-blue-800 font-medium">{i18n.t("Chi tiết", { ns: 'legacy', keySeparator: false })}</button>
                                        <button
                                            onClick={() => handleToggleStatus(dish)} disabled={!dish.has_published_recipe} title={!dish.has_published_recipe ? t('adminDish.draftActionBlocked') : undefined}
                                            className={`disabled:cursor-not-allowed disabled:opacity-40 ${dish.is_active ? "text-orange-600 hover:text-orange-800 font-medium" : "text-green-600 hover:text-green-800 font-medium"}`}
                                        >
                                            {dish.is_active ? i18n.t("Ẩn", { ns: 'legacy', keySeparator: false }) : i18n.t("Hiện", { ns: 'legacy', keySeparator: false })}
                                        </button>
                                        <button onClick={() => handleDelete(dish.dish_id)} disabled={!dish.has_published_recipe} title={!dish.has_published_recipe ? t('adminDish.draftActionBlocked') : undefined} className="text-red-600 hover:text-red-800 font-medium disabled:cursor-not-allowed disabled:opacity-40">{i18n.t("Xóa", { ns: 'legacy', keySeparator: false })}</button>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            <DishIngredientStockModal dish={stockDish} onClose={() => setStockDish(null)} />

            {/* Modal thêm món / chi tiết món */}
            {isModalOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center p-4"
                    style={{ backgroundColor: 'rgba(0, 0, 0, 0.5)' }}
                    onMouseDown={handleBackdropMouseDown}
                    onMouseUp={handleBackdropMouseUp}
                >
                    <div className="bg-white rounded-lg shadow-xl w-full max-w-6xl max-h-[90vh] flex flex-col overflow-hidden">
                        <div className="bg-red-600 px-6 py-4 flex justify-between items-center">
                            <h3 className="text-xl font-bold text-white">
                                {editingSuggestionId ? t('dishCommunity.editComplete') : editMode ? t('adminDish.titleDetail') : t('adminDish.titleNew')}
                            </h3>
                            <button onClick={handleCloseModal} disabled={busy || workflowBusy} className="text-white hover:text-gray-200 disabled:opacity-50">
                                <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>

                        <form onSubmit={handleSubmit} className="p-6 space-y-5 overflow-y-auto">
                            {draftLoading && <p role="status" className="text-sm text-gray-600 dark:text-gray-300">{t('adminDish.draftLoading')}</p>}
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <label className="block min-h-10 text-sm font-semibold text-gray-700 mb-1">
                                        {editMode && !isDraftDish ? t('adminDish.labelNameFixed') : t('adminDish.labelName')}
                                        {!editMode && " (*)"}
                                    </label>
                                    <input
                                        type="text" required readOnly={editMode && (!isDraftDish || !isEditing)} disabled={busy || workflowBusy || draftLoading}
                                        maxLength={255} value={formData.dish_name}
                                        onChange={e => {
                                            if (isDraftDish) {
                                                setFormData({ ...formData, dish_name: e.target.value });
                                                setImageValidationError('');
                                                return;
                                            }
                                            setFormData({ ...formData, dish_name: e.target.value });
                                            setDraftIngredients([]);
                                            setConfirmedIngredients([]);
                                            setRecipePreview(null);
                                            if (!editingSuggestionId) setWorkflowLanguage(null);
                                            setImageValidationError('');
                                        }}
                                        className={`w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:border-red-500 focus:ring-1 focus:ring-red-500 ${editMode && (!isDraftDish || !isEditing) ? 'bg-gray-100 cursor-not-allowed' : ''}`}
                                        placeholder={currentLanguage === 'en'
                                            ? t('adminDish.placeholderNameEn')
                                            : t('adminDish.placeholderNameVi')}
                                    />
                                </div>

                                <div>
                                    <label className="block min-h-10 text-sm font-semibold text-gray-700 mb-1">{t('adminDish.labelType')}{!editMode && " (*)"}</label>
                                    <select
                                        required disabled={busy || workflowBusy || (editMode && !isEditing)}
                                        value={formData.type_id}
                                        onChange={e => {
                                            const nextTypeId = e.target.value;
                                            const nextType = dishTypes.find((type) => String(type.type_id) === String(nextTypeId));
                                            if (nextType?.supports_tiered_portions === false) {
                                                const fixedPrice = [15000, 30000, 40000].includes(Number(formData.fixed_price ?? formData.price))
                                                    ? Number(formData.fixed_price ?? formData.price) : 30000;
                                                setFormData({ ...formData, type_id: nextTypeId, fixed_price: fixedPrice, price: fixedPrice, price_group: 'fixed' });
                                            } else {
                                                const group = PRICE_GROUPS[formData.price_group] ? formData.price_group : 'medium';
                                                setFormData({ ...formData, type_id: nextTypeId, price_group: group, price_options: PRICE_GROUPS[group], price: PRICE_GROUPS[group].standard });
                                            }
                                            setRecipePreview(null);
                                        }}
                                        className="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:border-red-500 focus:ring-1 focus:ring-red-500"
                                    >
                                        <option value="" disabled>{t('adminDish.selectType')}</option>
                                        {dishTypes.map(type => (
                                            <option key={type.type_id} value={type.type_id}>{i18n.t(type.type_name, { ns: 'legacy', keySeparator: false })}</option>
                                        ))}
                                    </select>
                                </div>

                                <div className="sm:col-span-2 lg:col-span-1">
                                    <label className="block min-h-10 text-sm font-semibold text-gray-700 mb-1">{isFixedPriceDishType ? (currentLanguage === 'en' ? 'Fixed dish price' : 'Giá cố định món') : (currentLanguage === 'en' ? 'Dish price group' : 'Nhóm giá / cỡ món')}</label>
                                    {isFixedPriceDishType ? (
                                        <select disabled={busy || workflowBusy || (editMode && !isEditing)} value={formData.fixed_price ?? formData.price} onChange={e => setFormData({ ...formData, fixed_price: Number(e.target.value), price: Number(e.target.value) })} className="w-full rounded border border-gray-300 px-3 py-2">
                                            {[15000, 30000, 40000].map((price) => <option key={price} value={price}>{formatMenuCurrency(price, currentLanguage)}</option>)}
                                        </select>
                                    ) : <select
                                        disabled={busy || (editMode && !isEditing)}
                                        value={formData.price_group || 'medium'}
                                        onChange={e => {
                                            const group = e.target.value;
                                            setFormData({ ...formData, price_group: group, price_options: PRICE_GROUPS[group], price: PRICE_GROUPS[group].standard });
                                        }}
                                        className="w-full rounded border border-gray-300 px-3 py-2"
                                    >
                                        <option value="small">{currentLanguage === 'en' ? 'Small' : 'Nhỏ'} · 12k / 15k / 20k</option>
                                        <option value="medium">{currentLanguage === 'en' ? 'Medium' : 'Vừa'} · 25k / 30k / 40k</option>
                                        <option value="large">{currentLanguage === 'en' ? 'Large' : 'Lớn'} · 35k / 40k / 50k</option>
                                    </select>}
                                </div>
                            </div>

                            <div className="grid gap-4 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
                                <div className="min-w-0">
                                    <label className="mb-2 block text-sm font-semibold text-gray-700">{t('adminDish.labelImage')}{!editMode && " (*)"}</label>
                                    <div className="flex min-h-[15rem] flex-col justify-center rounded-lg border-2 border-dashed border-gray-300 p-4 text-center">
                                        {previewImage && (
                                            <img src={previewImage} alt={t('adminDish.labelImage')} className="mx-auto mb-3 h-32 max-w-full object-contain" />
                                        )}
                                        <input
                                            type="file" ref={fileInputRef} accept="image/*"
                                            required={!editMode && !selectedImage} disabled={busy || workflowBusy || (editMode && !isEditing)}
                                            onChange={handleFileChange}
                                            className="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded file:border-0 file:text-sm file:font-semibold file:bg-red-50 file:text-red-700 hover:file:bg-red-100 cursor-pointer"
                                        />
                                    </div>
                                    {imageValidationError && (
                                        <p role="alert" className="mt-2 text-sm font-medium text-red-600">
                                            {renderMsg(imageValidationError)}
                                        </p>
                                    )}
                                </div>

                                {!isFixedPriceDishType && <div className="grid content-center gap-3">
                                    <label className="grid min-w-0 grid-cols-[minmax(0,1fr)_minmax(8rem,0.8fr)] items-center gap-3 text-sm font-semibold text-gray-700 dark:text-gray-200">
                                        <span>{currentLanguage === 'en' ? 'Minimum gross margin (%)' : 'Lãi gộp tối thiểu (%)'}</span>
                                        <input type="number" min="5" max="20" step="any" disabled={busy || workflowBusy || (editMode && !isEditing)} value={formData.minimum_gross_margin_percent ?? 10} onChange={e => { setFormData({ ...formData, minimum_gross_margin_percent: e.target.value }); }} className="w-full min-w-0 rounded border border-gray-300 bg-white px-3 py-2 text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                                    </label>
                                    <label className="grid min-w-0 grid-cols-[minmax(0,1fr)_minmax(8rem,0.8fr)] items-center gap-3 text-sm font-semibold text-gray-700 dark:text-gray-200">
                                        <span>{currentLanguage === 'en' ? 'Tax included in displayed price (%)' : 'Thuế đã gồm trong giá hiển thị (%)'}</span>
                                        <input type="number" min="0" max="10" step="any" disabled={busy || workflowBusy || (editMode && !isEditing)} value={formData.tax_percent_included ?? 0} onChange={e => { setFormData({ ...formData, tax_percent_included: e.target.value }); }} className="w-full min-w-0 rounded border border-gray-300 bg-white px-3 py-2 text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                                    </label>
                                    <label className="grid min-w-0 grid-cols-[minmax(0,1fr)_minmax(8rem,0.8fr)] items-center gap-3 text-sm font-semibold text-gray-700 dark:text-gray-200">
                                        <span>{t('adminDish.fixedCostPerServing')}</span>
                                        <input type="number" min={draftIngredients.some(item => quantityPayload(item).category === 'fixed') ? MIN_FIXED_COST : 0} max={MAX_FIXED_COST} step="any" aria-label={t('adminDish.fixedCostPerServingAria')} disabled={busy || workflowBusy || (editMode && !isEditing)} value={formData.fixed_cost_per_serving ?? 0} onChange={e => { setFormData({ ...formData, fixed_cost_per_serving: e.target.value }); }} className="w-full min-w-0 rounded border border-gray-300 bg-white px-3 py-2 text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                                    </label>
                                </div>}
                            </div>

                            <div>
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{t('adminDish.labelIngredients')}</label>
                                {editMode && !isEditing ? (
                                    <textarea
                                        rows={3} readOnly={editMode || !isEditing} disabled={busy}
                                        value={formData.ingredients}
                                        onChange={e => setFormData({ ...formData, ingredients: e.target.value })}
                                        className="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:border-red-500 focus:ring-1 focus:ring-red-500 resize-y"
                                    />
                                ) : (
                                    <div className="space-y-3">
                                        <div className="flex flex-col gap-2 sm:flex-row">
                                            <input
                                                type="text"
                                                readOnly
                                                aria-label={editMode ? t('adminDish.ingredientsHintEdit') : t('adminDish.ingredientsHintNew')}
                                                placeholder={editMode ? t('adminDish.ingredientsHintEdit') : t('adminDish.ingredientsHintNew')}
                                                className="min-w-0 flex-1 rounded border border-gray-300 px-3 py-2 text-gray-500"
                                            />
                                            <button
                                                type="button"
                                                onClick={handleAnalyzeIngredients}
                                                disabled={workflowBusy || busy || (!editMode && !selectedImage) || !formData.dish_name.trim()}
                                                className="shrink-0 rounded bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
                                            >
                                                {workflowAction === 'analyze' ? t('adminDish.btnAnalyzing') : t('adminDish.btnAnalyze')}
                                            </button>
                                        </div>
                                        {draftIngredients.map((ingredient, index) => (
                                            <div key={index} className="grid grid-cols-[minmax(0,1fr)_2.5rem] gap-2 rounded border border-red-600 p-3 sm:grid-cols-[minmax(0,1fr)_minmax(13rem,1fr)_2.5rem]">
                                                <input
                                                    aria-label={(workflowLanguage || currentLanguage) === 'en' ? t('adminDish.ingredientNameEn') : t('adminDish.ingredientNameVi')}
                                                    maxLength={255} value={ingredient[(workflowLanguage || currentLanguage) === 'en' ? 'name_en' : 'name_vi'] || ''}
                                                    disabled={workflowBusy || busy}
                                                    onChange={(event) => updateDraftIngredient(index, (workflowLanguage || currentLanguage) === 'en' ? 'name_en' : 'name_vi', event.target.value)}
                                                    className="min-w-0 rounded border border-gray-300 px-3 py-2"
                                                />
                                                <select
                                                    aria-label={t('adminDish.ingredientRole')}
                                                    disabled={workflowBusy || busy}
                                                    value={ingredient.role}
                                                    onChange={(event) => updateDraftIngredient(index, 'role', event.target.value)}
                                                    className="rounded border border-gray-300 px-3 py-2 sm:col-span-1"
                                                >
                                                    <option value="required_replaceable">{t('adminDish.roleReplaceable')}</option>
                                                    <option value="required_fixed">{t('adminDish.roleFixed')}</option>
                                                    <option value="optional">{t('adminDish.roleOptional')}</option>
                                                </select>
                                                <button type="button" onClick={() => removeDraftIngredient(index)} disabled={workflowBusy || busy} aria-label={t('adminDish.removeIngredient', { count: index + 1 })} className="col-start-2 row-span-2 row-start-1 rounded border border-red-300 text-xl font-bold text-red-600 hover:bg-red-50 disabled:opacity-50 sm:col-start-3 sm:row-span-1">−</button>
                                                {!isFixedPriceDishType && <div className="col-span-2 grid grid-cols-2 gap-2 sm:col-span-2 md:grid-cols-[minmax(8rem,0.9fr)_minmax(6rem,0.65fr)_minmax(10rem,1.3fr)_minmax(7rem,0.8fr)_minmax(7rem,0.8fr)_minmax(7rem,0.8fr)]">
                                                    <select aria-label={t('adminDish.quantityCategoryAria')} value={ingredient.quantity_category || classifyIngredient(ingredient)} disabled={workflowBusy || busy} onChange={e => updateDraftIngredient(index, 'quantity_category', e.target.value)} className="rounded border border-gray-300 px-2 py-2 text-sm">
                                                        <option value="fixed">{currentLanguage === 'en' ? 'Fixed ingredient' : 'Cố định'}</option><option value="starch">{currentLanguage === 'en' ? 'Starch' : 'Tinh bột'}</option><option value="protein">{currentLanguage === 'en' ? 'Protein' : 'Đạm'}</option><option value="mushroom">{currentLanguage === 'en' ? 'Mushroom' : 'Nấm'}</option><option value="other">{currentLanguage === 'en' ? 'Other main ingredient' : 'Thành phần chính khác'}</option>
                                                    </select>
                                                    <div className="rounded bg-gray-50 px-2 py-2 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-200">{currentLanguage === 'en' ? 'Cost comes from Inventory' : 'Giá vốn lấy từ Kho'}</div>
                                                    <div className="rounded bg-gray-50 px-2 py-2 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-200">{currentLanguage === 'en' ? 'Enter portions below' : 'Nhập lượng ở bước sau'}</div>
                                                </div>}
                                                {!ingredient.stock_quantity_unit && <label className="col-span-2 flex flex-wrap items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                                                    {t('adminDish.draftQuantityUnit')}
                                                    <select aria-label={t('adminDish.draftQuantityUnit')} value={ingredient.quantity_unit || ''} disabled={busy || workflowBusy} onChange={event => updateDraftIngredient(index, 'quantity_unit', event.target.value)} className="min-h-11 rounded border border-gray-300 px-3 py-2">
                                                        <option value="">—</option><option value="g">g</option><option value="ml">ml</option>
                                                    </select>
                                                </label>}
                                                {(!usesMeasuredStock(ingredient) || ingredient.approval_status !== 'approved') && <p className="col-span-2 text-xs font-medium text-amber-700 dark:text-amber-300">{t('adminDish.ingredientApprovalRequired')}</p>}
                                            </div>
                                        ))}
                                        <button type="button" onClick={addDraftIngredient} disabled={workflowBusy || busy || draftIngredients.length >= 40} className="inline-flex items-center gap-2 rounded border border-blue-600 px-3 py-2 font-semibold text-blue-600 hover:bg-blue-50 disabled:opacity-50"><span aria-hidden="true">＋</span>{t('adminDish.addIngredient')}</button>
                                        {draftIngredients.length > 0 && (
                                            <div className="flex flex-wrap items-center gap-3">
                                                <button
                                                    type="button"
                                                    onClick={handleConfirmIngredients}
                                                    disabled={workflowBusy || busy}
                                                    className="rounded bg-emerald-600 px-4 py-2 font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                                                >
                                                    {workflowAction === 'confirm'
                                                        ? t('adminDish.btnConfirming')
                                                        : t('adminDish.btnConfirm')}
                                                </button>
                                                {confirmedIngredients.length > 0 && confirmedIngredients.every(item => item.ingredient_id && item.approval_status === 'approved' && usesMeasuredStock(item)) && (
                                                    <span className="text-sm text-emerald-700">{t('adminDish.confirmedNote')}</span>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>

                            <div>
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{t('adminDish.labelRecipe')}</label>
                                {!editMode || isEditing ? (
                                    <div className="space-y-3">
                                        {recipePreview ? (
                                            <div className="space-y-3">
                                                <textarea aria-describedby="admin-recipe-word-limit" rows={5} value={recipePreview.recipe_instructions} onChange={(event) => setRecipePreview((current) => ({ ...current, recipe_instructions: event.target.value }))} className="w-full resize-y rounded border border-gray-300 px-3 py-2" />
                                                <p id="admin-recipe-word-limit" className="text-sm text-gray-600 dark:text-gray-300">{t('inputValidation.recipeWordLimit')}</p>
                                                <p className="text-sm text-gray-600 dark:text-gray-300">{recipePreview.quantity_message || t('adminDish.confirmServingQuantities')}</p>
                                                <div className="overflow-x-auto rounded border border-gray-200">
                                                    <table className="min-w-full text-sm"><thead className="bg-gray-50"><tr><th className="p-2 text-left">{currentLanguage === 'en' ? 'Ingredient' : 'Nguyên liệu'}</th><th className="p-2">{currentLanguage === 'en' ? 'Low' : 'Ít'}</th><th className="p-2">{currentLanguage === 'en' ? 'Standard' : 'Vừa'}</th><th className="p-2">{currentLanguage === 'en' ? 'High' : 'Nhiều'}</th></tr></thead><tbody>
                                                        {confirmedIngredients.map(item => (
                                                            <tr key={quantityKey(item)} className="border-t">
                                                                <td className="p-2">{ingredientNameForLanguage(item, workflowLanguage || currentLanguage)} ({quantityUnitLabel(item.quantity_unit)})<div className="mt-1 text-xs text-gray-500 dark:text-gray-300">{item.preparation_basis === 'input_weight' ? t('adminDish.rawInputBasis') : item.preparation_basis === 'edible_weight' && Number(item.yield_percent) > 0 ? t('adminDish.edibleWeightBasis', { yield: item.yield_percent }) : t('adminDish.preparationBasisPending')}</div></td>
                                                                {['low', 'standard', 'high'].map(tier => (
                                                                    <td key={tier} className="whitespace-nowrap p-2 text-center">
                                                                        <input type="number" min="0.01" max="99999999.99" step="any" aria-label={`${ingredientNameForLanguage(item, workflowLanguage || currentLanguage)} ${tier}`} value={recipePreview.quantities?.[quantityKey(item)]?.[tier] ?? ''} onChange={event => setRecipePreview(current => ({
                                                                            ...current,
                                                                            quantities: { ...current.quantities, [quantityKey(item)]: { ...current.quantities?.[quantityKey(item)], [tier]: event.target.value } },
                                                                        }))} className="w-24 rounded border border-gray-300 px-2 py-2 text-center dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                                                                    </td>
                                                                ))}
                                                            </tr>
                                                        ))}
                                                    </tbody><tfoot><DishBudgetRow rows={confirmedIngredients} quantities={recipePreview.quantities} pricing={recipeBudgetPricing} /></tfoot></table>
                                                </div>
                                            </div>
                                        ) : (
                                            <input
                                                type="text"
                                                readOnly
                                                aria-label={t('adminDish.recipeAria')}
                                                placeholder={editMode ? t('adminDish.recipeHintEdit') : t('adminDish.recipeHintNew')}
                                                className="w-full rounded border border-gray-300 px-3 py-2 text-gray-500"
                                            />
                                        )}
                                    </div>
                                ) : getRecipeSteps(formData.recipe_instructions).length > 0 ? (
                                    <ol className="list-decimal list-inside space-y-1 text-gray-700">
                                        {getRecipeSteps(formData.recipe_instructions).map((step, index) => <li key={`${index}-${step}`}>{step}</li>)}
                                    </ol>
                                ) : (
                                    <p className="text-gray-500">{t('adminDish.noRecipe')}</p>
                                )}
                            </div>

                            {isDraftDish && !isEditing && confirmedIngredients.some(item => !item.ingredient_id || item.approval_status !== 'approved') && <section className="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                                <h3 className="font-semibold">{t('adminDish.draftInventoryPending')}</h3>
                                <ul className="mt-2 list-inside list-disc">{confirmedIngredients.filter(item => !item.ingredient_id || item.approval_status !== 'approved').map((item, index) => <li key={quantityKey(item) ?? index}>{ingredientNameForLanguage(item, currentLanguage)} — {t(item.ingredient_id ? 'adminDish.draftIngredientUnapproved' : 'adminDish.draftIngredientMissing')}</li>)}</ul>
                            </section>}

                            {editMode && !isEditing && <IngredientQuantityTables
                                dish={isDraftDish ? {
                                    ingredient_rules: confirmedIngredients.map((item, index) => ({ ingredient_id: item.ingredient_id || `draft-${index}`, ingredient: { ingredient_name: item.name_en, ingredient_name_vi: item.name_vi } })),
                                    recipe_measurements: confirmedIngredients.map((item, index) => ({ ingredient_id: item.ingredient_id || `draft-${index}`, is_variable: (item.quantity_category || classifyIngredient(item)) !== 'fixed', quantity_unit: item.quantity_unit || item.quantities?.unit,
                                        quantity_low: recipePreview?.quantities?.[quantityKey(item)]?.low, quantity_standard: recipePreview?.quantities?.[quantityKey(item)]?.standard, quantity_high: recipePreview?.quantities?.[quantityKey(item)]?.high })),
                                } : selectedDish}
                                language={currentLanguage}
                                t={t}
                            />}


                            {editMode && !dishes.find((dish) => Number(dish.dish_id) === Number(selectedDishId))?.has_published_recipe && <p role="status" className="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">{t('adminDish.recipeMissingPublishHelp')}</p>}
                            {editMode && editingPublishedDish && <p role="status" className="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">{t('adminDish.publishedRecipeDraftOnly')}</p>}
                            {isEditing && !isDishFormComplete() && <p role="status" className="text-sm text-red-700">{t(editRequiresReconfirmation ? 'adminDish.errNeedReconfirm' : 'adminDish.completeFieldsBeforeSave')}</p>}
                            <div className="pt-4 border-t border-gray-200 flex flex-wrap justify-between gap-3">
                                {(isEditing || !editMode) && <button type="button" onClick={() => handleSaveRecipeDraft()} disabled={busy || workflowBusy || draftLoading || editingPublishedDish || !formData.dish_name.trim() || !formData.type_id} className="min-h-11 px-4 py-2 border border-amber-600 text-amber-800 rounded font-semibold disabled:opacity-50">{t('adminDish.saveDraft')}</button>}
                                {isDraftDish && <button type="button" onClick={() => isEditing ? handleSaveRecipeDraft(true) : handlePublishRecipeDraft()} disabled={busy || workflowBusy || draftLoading || (!isEditing && !savedDraftVersion)} className="min-h-11 rounded bg-red-600 px-4 py-2 font-semibold text-white hover:bg-red-700 disabled:opacity-50">{busy ? t('adminDish.btnCreating') : t('adminDish.btnCreate')}</button>}
                                {!isDraftDish && savedDraftVersion && selectedDishId && !isEditing && <button type="button" onClick={handlePublishRecipeDraft} disabled={busy || workflowBusy || draftLoading || editingPublishedDish} className="min-h-11 rounded bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t('adminDish.btnSaveChanges')}</button>}
                                {editMode ? (
                                    <>
                                        <button
                                            type="button"
                                            onClick={isEditing ? handleCancelEditing : () => setIsEditing(true)}
                                            disabled={busy || draftLoading || editingPublishedDish}
                                            className="px-4 py-2 border border-gray-300 rounded text-gray-700 hover:bg-gray-50 font-semibold disabled:opacity-50"
                                        >{isEditing ? t('adminDish.btnBack') : t('adminDish.btnEdit')}</button>
                                        {isEditing && !isDraftDish ? (
                                            <button
                                                type="submit"
                                                disabled={busy || workflowBusy || editingPublishedDish || editRequiresReconfirmation || !isDishFormComplete()}
                                                className="px-4 py-2 bg-red-600 rounded text-white hover:bg-red-700 font-semibold disabled:opacity-50"
                                            >{busy ? t('adminDish.btnSaving') : t('adminDish.btnSaveChanges')}</button>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={handleCloseModal}
                                                className="px-4 py-2 bg-gray-600 rounded text-white hover:bg-gray-700 font-semibold"
                                            >{t('adminDish.btnClose')}</button>
                                        )}
                                    </>
                                ) : (
                                    <>
                                        <button
                                            type="button"
                                            onClick={handleCloseModal}
                                            className="px-4 py-2 border border-gray-300 rounded text-gray-700 hover:bg-gray-50 font-semibold"
                                        >{t('adminDish.btnCancel')}</button>
                                        <button
                                            type="submit"
                                            disabled={busy || workflowBusy || draftLoading || !isDishFormComplete()}
                                            className="px-4 py-2 bg-red-600 rounded text-white hover:bg-red-700 font-semibold disabled:opacity-50"
                                        >{busy
                                            ? t('adminDish.btnCreating')
                                            : t('adminDish.btnCreate')}</button>
                                    </>
                                )}
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Modal chi tiết đánh giá của 1 món */}
            <Modal
                isOpen={!!reviewDish}
                title={reviewDish ? translateDishName(reviewDish) : ''}
                className="max-w-lg"
                onClose={() => setReviewDish(null)}
                cancelText="Đóng"
            >
                {!reviewSummary ? (
                    <TableLoading />
                ) : reviewSummary.review_count === 0 ? (
                    <p className="py-6 text-center text-gray-500">{i18n.t("Chưa có đánh giá", { ns: 'legacy', keySeparator: false })}</p>
                ) : (
                    <>
                        <p className="mb-4 text-gray-700">
                            <span className="text-yellow-500 text-xl">★</span>{' '}
                            <span className="font-bold text-lg">{Number(reviewSummary.avg_rating).toFixed(1)}</span>
                            <span className="text-gray-500"> / 5 ({reviewSummary.review_count}{" " + i18n.t("đánh giá)", { ns: 'legacy', keySeparator: false })}</span>
                        </p>
                        <div className="space-y-3">
                            {reviewList.map((r) => (
                                <div key={r.review_id} className="border-b border-gray-100 pb-3 last:border-b-0">
                                    <div className="flex flex-wrap items-center justify-between gap-x-3">
                                        <span className="font-semibold text-gray-800">{r.username}</span>
                                        <span className="text-xs text-gray-500">{formatReviewDate(r.created_at)}</span>
                                    </div>
                                    <div className="text-lg leading-none">
                                        <span className="text-yellow-400">{'★'.repeat(r.rating)}</span>
                                        <span className="text-gray-300">{'★'.repeat(5 - r.rating)}</span>
                                    </div>
                                    {r.comment && <p className="mt-1 text-sm text-gray-700 break-words">{r.comment}</p>}
                                </div>
                            ))}
                        </div>
                        {reviewHasMore && (
                            <div className="mt-4 text-center">
                                <button
                                    onClick={() => loadReviews(reviewDish.dish_id, reviewPage + 1)}
                                    disabled={reviewLoading}
                                    className="text-blue-600 underline hover:text-blue-800 disabled:opacity-50"
                                >
                                    {reviewLoading ? i18n.t("Đang tải...", { ns: 'legacy', keySeparator: false }) : i18n.t("Xem thêm", { ns: 'legacy', keySeparator: false })}
                                </button>
                            </div>
                        )}
                    </>
                )}
            </Modal>

            {/* Modal thông báo (thay cho alert) */}
            <Modal
                isOpen={Boolean(alertMessage)}
                title={alertMessage === 'adminDish.quantityBudgetExceeded' ? t('inventory.errorTitle') : i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                showHeaderClose
                showFooterClose={false}
                onClose={() => setAlertMessage('')}
            >
                <p className="text-gray-700">{renderMsg(alertMessage)}</p>
            </Modal>

            {/* Modal xác nhận (thay cho window.confirm) */}
            <Modal
                isOpen={Boolean(confirmState)}
                title={i18n.t("Xác nhận", { ns: 'legacy', keySeparator: false })}
                onClose={() => setConfirmState(null)}
                onConfirm={confirmState?.onConfirm}
                confirmText="Xác nhận"
                cancelText="Hủy"
            >
                <p className="text-gray-700">{confirmState?.key ? t(confirmState.key, {
                    ...(confirmState.dish ? { dish: translateDishName(confirmState.dish) } : {}),
                }) : ''}</p>
            </Modal>
        </AdminPageShell>
    );
};

export default AdminMenuManagement;

function CustomerSuggestionCard({ suggestion, dishTypes, onEdit }) {
    const { t, i18n: translator } = useTranslation();
    const typeName = dishTypes.find(type => Number(type.type_id) === Number(suggestion.type_id))?.type_name;
    const english = suggestion.language === 'en';
    return <article className="grid gap-4 rounded-lg border border-yellow-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900 md:grid-cols-[150px_1fr]">
        <div><img src={suggestion.image_url} alt="" className="aspect-square w-full rounded object-cover"/><p className="mt-2 text-sm font-semibold">{suggestion.vote_count} {t('dishCommunity.votes')}</p><p className="text-xs text-gray-500">{suggestion.cycle_key}</p></div>
        <div className="min-w-0 space-y-2 text-sm text-gray-700 dark:text-gray-200">
            <h3 className="text-lg font-bold">{suggestion.dish_name}</h3>
            <p>{t('dishCommunity.menuType')}: {typeName ? translator.t(typeName, { ns: 'legacy', keySeparator: false }) : '—'} · {suggestion.username || ''}</p>
            <p><strong>{t('dishCommunity.ingredients')}:</strong> {suggestion.ingredients}</p>
            <p className="whitespace-pre-wrap break-words"><strong>{t('dishCommunity.instructions')}:</strong> {suggestion.recipe_instructions}</p>
            <p className="text-xs text-gray-500">{english ? t('dishCommunity.submittedInEnglish') : t('dishCommunity.submittedInVietnamese')}</p>
            <div className="pt-2"><button onClick={onEdit} className="rounded bg-blue-600 px-4 py-2 font-semibold text-white">{t('dishCommunity.editComplete')}</button></div>
        </div>
    </article>;
}
