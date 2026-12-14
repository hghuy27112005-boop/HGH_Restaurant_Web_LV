import React, { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import api from '../../services/api';
import { AdminPageShell } from '../../components/AdminUI';
import { Modal } from '../../components/Shared';
import InventoryReport from './InventoryReport';
import InventoryDishSearch from './InventoryDishSearch';
import InventoryHistory from './InventoryHistory';
import {DocumentSearch} from './InventorySearch';
import InventoryDocumentsTable from './InventoryDocumentsTable';
import { Pagination, todayDateFilter, dateFilterToParams } from './Orders/orderTools';
import InventoryCatalogEditor from './InventoryCatalogEditor';
import InventoryDocumentEditor from './InventoryDocumentEditor';
import InventoryErrorModal from './InventoryErrorModal';
import InventoryIngredientDetails from './InventoryIngredientDetails';
import { displayName, displayDecimal, inventoryIngredientStatus, inventoryMoney, nextInventorySort, compareInventoryRows, ingredientCodeMatches, localizedInventoryText } from './inventoryUtils';
import './inventory.css';
const blankIngredient = {
  ingredient_key: '',
  ingredient_name_vi: '',
  ingredient_name: '',
  ingredient_group: 'other',
  stock_kind: 'solid',
  quantity_unit: 'g',
  purchase_unit: 'kg',
  purchase_to_stock_factor: '1000',
  ingredient_price: '',
  preparation_basis: 'input_weight',
  yield_percent: '',
  minimum_stock: '0',
  expiry_warning_days: 30
};
const blankLine = () => ({
  ingredient_id: '',
  quantity: '',
  document_quantity: '',
  unit_price: '',
  batch_code: '',
  expiry_date: '',
  note: ''
});
export default function InventoryWorkspace() {
  const {
    t,
    i18n
  } = useTranslation();
  const tr = k => t(`inventory.${k}`);
  const en = i18n.resolvedLanguage?.startsWith('en');
  const countForm = useRef(null);
  const correctionForm = useRef(null);
  const [sort, setSort] = useState({field: 'ingredientCode', direction: 'asc'});
  const documentRequest = useRef(0);
  const historyRequest = useRef(0);
  const [historyDates, setHistoryDates] = useState(todayDateFilter);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [holdsLast, setHoldsLast] = useState(1);
  const [usageType, setUsageType] = useState('consumed');
  const [documentsLoading, setDocumentsLoading] = useState(true);
  const [missingDishIngredients, setMissingDishIngredients] = useState([]);
  const [dishIngredientIds, setDishIngredientIds] = useState(null);
  const [catalogFilter, setCatalogFilter] = useState({mode: '', value: ''});
  const [documentFilter, setDocumentFilter] = useState({});
  const [tab, setTab] = useState('catalog'),
    [rows, setRows] = useState([]),
    [docs, setDocs] = useState({
      data: []
    }),
    [page, setPage] = useState(1),
    [history, setHistory] = useState([]),
    [historyPage, setHistoryPage] = useState(1),
    [historyLast, setHistoryLast] = useState(1),
    [holds, setHolds] = useState([]),
    [historyTab, setHistoryTab] = useState('movements');
  const [error, setError] = useState(''),
    [busy, setBusy] = useState(false),
    [editor, setEditor] = useState(null),
    [kind, setKind] = useState(null),
    [lines, setLines] = useState([blankLine()]),
    [reason, setReason] = useState(''),
    [requestKey, setRequestKey] = useState(''),
    [count, setCount] = useState(null),
    [countQty, setCountQty] = useState(''),
    [countCost, setCountCost] = useState(''),
    [ingredientDetail, setIngredientDetail] = useState(null),
    [correction, setCorrection] = useState(null);
  const fail = e => setError(typeof e === 'string' ? e : (Object.values(e.response?.data?.errors || {}).flat().join('\n') || e.response?.data?.message || tr('failed')));
  const resetCatalogSearch = () => {setMissingDishIngredients([]);setDishIngredientIds(null);setCatalogFilter({mode: '', value: ''}); setSort({field: 'ingredientCode', direction: 'asc'});};
  const resetDocumentSearch = () => {documentRequest.current += 1; setDocumentFilter({}); setPage(1); setDocs({data: []}); setDocumentsLoading(true);};
  const changeTab = next => {
    if (next === tab) return;
    resetCatalogSearch();
    resetDocumentSearch();
    historyRequest.current += 1;
    setHistoryDates(todayDateFilter());
    setHistoryTab('movements');
    setUsageType('consumed');
    setHistoryPage(1);
    setHistory([]);
    setHolds([]);
    setTab(next);
  };
  useEffect(() => () => {documentRequest.current += 1; historyRequest.current += 1;}, []);
  const startCorrection = document => {
    if (document.order_id) { fail(t('inventory.cannotReverseCooking', {code: document.code, order: document.order_id})); return; }
    if (document.reverses_document_id) { fail(tr('cannotReverseCorrection')); return; }
    setCorrection(document);
    setReason('');
  };
  const loadDocuments = async () => {
    const request = ++documentRequest.current;
    setDocumentsLoading(true);
    try {
      const response = await api.get('/admin/stocks/documents', {params: {page, ...documentFilter}});
      if (request === documentRequest.current) setDocs(response.data);
    } catch (e) {
      if (request === documentRequest.current) fail(e);
    } finally {
      if (request === documentRequest.current) setDocumentsLoading(false);
    }
  };
  const loadHistory = async () => {
    const request = ++historyRequest.current;
    setHistoryLoading(true);
    const params = {page: historyPage, ...dateFilterToParams(historyDates)};
    const results = await Promise.allSettled([api.get('/admin/stocks/ingredients/history', {params: {...params, grouped: true}}), api.get('/admin/stocks/reservations', {params: {...params, by_dish: true, usage_type: usageType}})]);
    if (request !== historyRequest.current) return;
    results.forEach((result, index) => {
      if (result.status === 'rejected') {fail(result.reason); return;}
      const data = result.value.data;
      if (index === 0) {setHistory(data.data); setHistoryLast(data.last_page || 1);}
      else {setHolds(data.data); setHoldsLast(data.last_page || 1);}
    });
    setHistoryLoading(false);
  };
  const load = async () => {
    const results = await Promise.allSettled([loadDocuments(), api.get('/admin/stocks/ingredients/by-date').then(response => setRows(response.data.data)), loadHistory()]);
    results.forEach(result => {if (result.status === 'rejected') fail(result.reason);});
  };
  useEffect(() => {load();}, []);
  useEffect(() => {
    if (tab !== 'history') return;
    loadHistory();
    return () => {historyRequest.current += 1;};
  }, [tab, historyPage, historyDates, historyTab, usageType]);
  useEffect(() => {
    if (tab !== 'documents') return;
    const timer = setTimeout(loadDocuments, 200);
    return () => { clearTimeout(timer); documentRequest.current += 1; };
  }, [tab, page, documentFilter]);
  const run = async fn => {
    setBusy(true);
    try {
      await fn();
      await load();
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };
  const name = r => displayName(en ? r.ingredient_name_en : r.ingredient_name_vi);
  const ingredientStatus = inventoryIngredientStatus;
  const filtered = rows.filter(row => {
    if (dishIngredientIds !== null && !dishIngredientIds.includes(row.ingredient_id)) return false;
    if (!catalogFilter.value || !catalogFilter.mode) return true;
    return catalogFilter.mode === 'code' ? ingredientCodeMatches(row.ingredient_code, catalogFilter.value) : name(row).toLocaleLowerCase().includes(catalogFilter.value.toLocaleLowerCase());
  }).sort((a, b) => compareInventoryRows(a, b, sort));
  const openDocument = k => {
    setKind(k);
    setLines([blankLine()]);
    setReason('');
    setRequestKey(crypto.randomUUID());
  };
  const submitDocument = confirm => run(async () => {
    const items = lines.map(line => ({...Object.fromEntries(['ingredient_id','quantity','document_quantity','unit_price','expiry_date'].map(k => [k, line[k] === '' || line[k] === undefined ? null : line[k]])), quantity_basis: 'purchase'}));
    await api.post('/admin/stocks/documents', {
      kind,
      reason,
      items,
      confirm,
      request_key: requestKey
    });
    setKind(null);
    changeTab('documents');
  });
  const download = async d => {
    const tab = window.open('about:blank', '_blank');
    if (!tab) { fail(tr('pdfBlocked')); return; }
    try {
      tab.document.title = tr('pdf');
      tab.document.body.textContent = tr('loading');
      const response = await api.get(`/admin/stocks/documents/${d.id}/pdf`, {
        params: {
          language: en ? 'en' : 'vi'
        },
        responseType: 'blob'
      });
      const url = URL.createObjectURL(response.data);
      tab.location.replace(url);
      const timer = window.setInterval(() => { if (tab.closed) { window.clearInterval(timer); URL.revokeObjectURL(url); } }, 1000);
    } catch (e) {
      tab?.close();
      fail(e);
    }
  };
  return <AdminPageShell title={t('inventory.title')} actions={<nav className="inventory-main-tabs inline-flex flex-wrap rounded-lg border-2 border-red-600 overflow-hidden bg-white max-w-full">{['catalog', 'documents', 'history', 'reports'].map(k => <button type="button" key={k} aria-pressed={tab === k} className={`px-3 sm:px-5 py-2 text-sm font-bold transition whitespace-nowrap ${tab === k ? 'bg-red-600 text-white' : 'bg-white text-red-600 hover:bg-red-50'}`} onClick={() => changeTab(k)}>{tr(k)}</button>)}</nav>}><div className="inventory-workspace space-y-4">
 <InventoryErrorModal error={error} onClose={() => setError('')} />
 {tab === 'reports' ? <InventoryReport /> : <>
 
 {tab === 'documents' && <div className="inventory-toolbar"><DocumentSearch onApply={filters => {setPage(1); setDocumentFilter(filters);}} onReset={resetDocumentSearch} onError={fail} /></div>}
 {tab === 'catalog' && <><div className="inventory-toolbar inventory-catalog-toolbar"><InventoryDishSearch onMissingChange={setMissingDishIngredients} rows={rows} onIngredientApply={setCatalogFilter} onApply={setDishIngredientIds} onReset={resetCatalogSearch} onError={fail} /><div className="inventory-create-actions flex flex-wrap gap-2"><button onClick={() => setEditor({
              ...blankIngredient
            })}>{tr('create')}</button><button onClick={() => openDocument('receipt')}>{tr('newReceipt')}</button><button onClick={() => openDocument('issue')}>{tr('newIssue')}</button></div></div>
 <div className="inventory-catalog-scroll"><table className="inventory-catalog-table inventory-main-catalog-table"><colgroup>{[13,15,12,7,7,7,7,32].map((width, index) => <col key={index} style={{width: `${width}%`}} />)}</colgroup><thead><tr>{['ingredientCode','ingredientColumn','statusColumn','unitColumn','onHand','held','available','actionsColumn'].map(key => <th key={key} aria-sort={['ingredientCode','onHand','held','available'].includes(key) ? (sort.field === key ? (sort.direction === 'desc' ? 'descending' : 'ascending') : 'none') : undefined}>{['ingredientCode','onHand','held','available'].includes(key) ? <button className="inventory-sort-button" type="button" onClick={() => setSort(previous => nextInventorySort(previous, key))}>{tr(key)}<svg aria-hidden="true" width="12" height="16" viewBox="0 0 12 16"><polygon points="6,0 0,6 12,6" fill="white"/><polygon points="0,10 12,10 6,16" fill="white"/></svg></button> : tr(key)}</th>)}</tr></thead><tbody>{filtered.map(r => <tr key={r.ingredient_id}><td>{r.ingredient_code}</td><td><strong>{name(r)}</strong></td><td><span className={`inventory-status inventory-status-${ingredientStatus(r)}`}>{tr(ingredientStatus(r))}</span></td><td>{r.unit_code}</td><td>{r.on_hand} {r.unit_code}</td><td>{r.reserved} {r.unit_code}</td><td><strong>{r.available} {r.unit_code}</strong></td><td>
 <div className="inventory-row-actions"><button className="inventory-action-edit" onClick={() => setEditor({
                  ...blankIngredient,
                  ...r,
                  ingredient_name: r.ingredient_name_en,
                  quantity_unit: r.unit_code
                })}>{tr('edit')}</button><button className={r.is_discontinued ? 'inventory-action-reactivate' : 'inventory-action-discontinue'} disabled={busy} onClick={() => run(() => api.patch(`/admin/stocks/catalog/${r.ingredient_id}/status`, {
                  is_discontinued: !r.is_discontinued
                }))}>{tr(r.is_discontinued ? 'reactivate' : 'discontinue')}</button>{r.approval_status !== 'approved' && <button className="inventory-action-approve" onClick={() => run(() => api.put(`/admin/stocks/ingredients/${r.ingredient_id}/approve`, {
                  ...r,
                  ingredient_name: r.ingredient_name_en,
                  quantity_unit: r.unit_code
                }))}>{tr('approve')}</button>}<button className="inventory-action-count" onClick={() => {
                  setCount(r);
                  setCountQty('');
                  setCountCost('');
                  setReason('');
                }}>{tr('count')}</button><button className="inventory-action-details" onClick={() => setIngredientDetail(r)}>{tr('details')}</button></div>
 </td></tr>)}{!filtered.length && <tr><td colSpan={8}>{tr('empty')}</td></tr>}</tbody></table></div>{missingDishIngredients.length > 0 && <p className="inventory-missing-ingredients" role="status">{t('inventory.missingDishIngredients', {names: [...new Set(missingDishIngredients.map(row => displayName(en ? row.name_en : row.name_vi)).filter(Boolean))].join(', ')})}</p>}</>}
 {tab === 'documents' && <>{documentsLoading && <p role="status">{tr('loading')}</p>}<InventoryDocumentsTable documents={docs.data} rows={rows} loading={documentsLoading} busy={busy} onPdf={download} onCorrection={startCorrection} onEdit={document => { setKind(document.kind); setLines(document.draft_items.map(line => ({...blankLine(), ...line}))); setReason(document.reason || ''); setRequestKey(document.request_key); }} onTransition={(document, action) => run(() => api.post(`/admin/stocks/documents/${document.id}/transition`, {action}))} /></>}
 {tab === 'history' && <InventoryHistory dates={historyDates} onDatesChange={value => {setHistoryPage(1); setHistoryDates(value);}} active={historyTab} onTabChange={value => {setHistoryPage(1); setUsageType('consumed'); setHolds([]); setHistoryTab(value);}} usageType={usageType} onUsageTypeChange={value => {setHistoryPage(1); setHolds([]); setUsageType(value);}} movements={history} reservations={holds} loading={historyLoading} />}
 </>}
 <InventoryCatalogEditor editor={editor} setEditor={setEditor} busy={busy} onError={fail} onSave={() => run(async () => {
    const payload = Object.fromEntries(['ingredient_name_vi','ingredient_name','ingredient_group','purchase_unit','purchase_to_stock_factor','ingredient_price','minimum_stock','expiry_warning_days','stock_kind','preparation_basis','yield_percent'].map(key => [key, editor[key]]));
    payload.quantity_unit = editor.stock_kind === 'solid' ? 'g' : 'ml';
    payload.yield_percent = editor.yield_percent || null;
    if (editor.ingredient_id) await api.put(`/admin/stocks/catalog/${editor.ingredient_id}`, payload);
    else await api.post('/admin/stocks/catalog', payload);
    setEditor(null);
 })} />
 {ingredientDetail && <InventoryIngredientDetails key={ingredientDetail.ingredient_id} ingredient={ingredientDetail} status={ingredientStatus(ingredientDetail)} onClose={() => setIngredientDetail(null)} onError={fail} />}
 {kind && <InventoryDocumentEditor key={requestKey} kind={kind} lines={lines} setLines={setLines} rows={rows} reason={reason} setReason={setReason} busy={busy} onClose={() => setKind(null)} onSave={submitDocument} onError={fail} />}
 <Modal isOpen={!!correction} title={tr('correction')} showHeaderClose onClose={() => setCorrection(null)} onConfirm={() => correctionForm.current?.requestSubmit()} confirmText={tr('save')} cancelText={tr('close')} confirmDisabled={busy}><form ref={correctionForm} className="inventory-workspace space-y-3" onSubmit={e => {
          e.preventDefault();
          run(async () => {
            await api.post(`/admin/stocks/documents/${correction.id}/transition`, {
              action: 'reverse',
              reason
            });
            setCorrection(null);
          });
        }}><p>{tr('correctionNotice')}</p><label>{tr('reason')}<input required value={reason} onChange={e => setReason(e.target.value)} /></label></form></Modal>
 <Modal isOpen={!!count} title={tr('count')} showHeaderClose onClose={() => setCount(null)} onConfirm={() => countForm.current?.requestSubmit()} confirmText={tr('save')} cancelText={tr('close')} confirmDisabled={busy}><form ref={countForm} className="inventory-workspace space-y-3" onSubmit={e => {
          e.preventDefault();
          run(async () => {
            await api.post('/admin/stocks/ingredients/adjust', {
              ingredient_id: count.ingredient_id,
              counted_quantity: countQty,
              surplus_cost_per_stock_unit: Number(countQty) > Number(count.on_hand) && countCost !== '' ? countCost : undefined,
              unit: count.unit_code,
              reason
            });
            setCount(null);
          });
        }}><label>{t('inventory.countQuantity', {unit: count?.unit_code || ''})}<input required type="number" min="0" step="0.001" value={countQty} onChange={e => setCountQty(e.target.value)} /></label>{Number(countQty) > Number(count?.on_hand) && <><label>{t('inventory.surplusCost', {currency: tr('currency'), unit: count?.unit_code})}<input type="number" min="0" step="0.000001" value={countCost} onChange={e => setCountCost(e.target.value)} /></label><p>{tr('surplusCostHint')}</p></>}<label>{tr('reason')}<input required value={reason} onChange={e => setReason(e.target.value)} /></label></form></Modal>

 </div>{tab === 'documents' && <Pagination currentPage={page} lastPage={docs.last_page || 1} onChange={setPage} showSinglePage />}{tab === 'history' && <Pagination currentPage={historyPage} lastPage={historyTab === 'movements' ? historyLast : holdsLast} onChange={setHistoryPage} showSinglePage />}</AdminPageShell>;
}
