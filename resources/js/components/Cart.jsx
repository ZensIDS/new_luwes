import React, { useEffect, useRef, useState } from "react";
import { createRoot } from "react-dom/client";
import axios from "axios";
import Swal from "sweetalert2";
import Barcodes from "./Barcodes.jsx";
import CartTable from "./CartTable";
import Gallery from "./Gallery";
import KresekModal from "./KresekModal";
import CashbackModal from "./CashbackModal";
import PaymentModal from "./PaymentModal";
import ReprintModal from "./ReprintModal";
import { SHOW_PAYMENT_REFERENCE, parseIdNumber } from "../utils";

// Awalan kode voucher (sama dengan Voucher::CODE_PREFIX di backend).
const VOUCHER_PREFIX = "VCRL";
const isVoucherCode = (value) => String(value || "").trim().toUpperCase().startsWith(VOUCHER_PREFIX);

// Minimal karakter untuk mencari produk di modal Cari Produk (F2).
const MIN_PRODUCT_SEARCH_LENGTH = 3;

const ProductSearchModal = ({ open, inputRef, search, onSearch, products, productsLoading, productsHasMore, productsLoadingMore, onLoadMore, onAddProduct, onClose }) => {
    const listRef = useRef(null);
    const sentinelRef = useRef(null);

    useEffect(() => {
        if (open) window.setTimeout(() => inputRef.current?.focus(), 0);
    }, [open, inputRef]);

    // Daftar hasil di-scroll di dalam modal; saat ujung bawah terlihat, halaman berikutnya dimuat otomatis
    // (termasuk bila 10 baris pertama belum memenuhi tinggi daftar).
    useEffect(() => {
        if (!open || !productsHasMore || productsLoadingMore || productsLoading) return undefined;
        const sentinel = sentinelRef.current;
        const root = listRef.current;
        if (!sentinel || !root || typeof IntersectionObserver === "undefined") return undefined;
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) onLoadMore();
        }, { root, rootMargin: "120px" });
        observer.observe(sentinel);
        return () => observer.disconnect();
    }, [open, productsHasMore, productsLoadingMore, productsLoading, products.length, onLoadMore]);

    if (!open) return null;

    const hasSearchTerm = String(search || "").trim().length >= MIN_PRODUCT_SEARCH_LENGTH;

    return (
        <div
            role="dialog"
            aria-modal="true"
            onClick={onClose}
            style={{ position: "fixed", inset: 0, zIndex: 1040, background: "rgba(0,0,0,.45)", padding: "5vh 15px" }}
        >
            <div
                onClick={(event) => event.stopPropagation()}
                style={{ background: "#fff", maxWidth: 1100, maxHeight: "90vh", margin: "0 auto", overflow: "auto", borderRadius: 4, boxShadow: "0 8px 30px rgba(0,0,0,.3)" }}
            >
                <div className="box-header with-border">
                    <button type="button" className="close" onClick={onClose} aria-label="Tutup">&times;</button>
                    <h3 className="box-title"><i className="fa fa-search"></i> Cari Produk <small>(F2)</small></h3>
                </div>
                <div className="box-body">
                    <input
                        ref={inputRef}
                        type="search"
                        className="form-control input-lg"
                        placeholder="Cari dari awal nama, kode, atau barcode produk"
                        value={search}
                        onChange={(event) => onSearch(event.target.value)}
                        autoComplete="off"
                    />
                    <p className="text-muted small">Tekan Tab lalu Enter untuk memilih produk, atau klik produk untuk memasukkannya ke transaksi.</p>
                    {!hasSearchTerm && <p className="text-muted">Ketik minimal {MIN_PRODUCT_SEARCH_LENGTH} karakter untuk mencari produk.</p>}
                    {hasSearchTerm && productsLoading && <p className="text-muted">Memuat produk outlet...</p>}
                    {hasSearchTerm && !productsLoading && !products.length && <p className="text-muted">Produk tidak ditemukan di outlet ini.</p>}
                    {hasSearchTerm && !productsLoading && products.length > 0 && (
                        <div
                            ref={listRef}
                            style={{ maxHeight: "55vh", overflowY: "auto" }}
                            onScroll={(event) => {
                                const box = event.currentTarget;
                                if (productsHasMore && box.scrollHeight - box.scrollTop - box.clientHeight < 80) onLoadMore();
                            }}
                        >
                            <Gallery products={products} addProductToCart={onAddProduct} />
                            <div ref={sentinelRef} style={{ height: 1 }} />
                            {productsLoadingMore && <p className="text-muted text-center">Memuat produk lainnya...</p>}
                            {!productsHasMore && !productsLoadingMore && <p className="text-muted small text-center">Semua hasil sudah tampil ({products.length} produk).</p>}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
};

const Cart = () => {
    const outlet = window.outlet || {};
    const outletProductsUrl = window.POS_PRODUCTS_URL || (outlet.id ? `/outlet/${outlet.id}/products` : "");
    const [cart, setCart] = useState([]);
    const [products, setProducts] = useState([]);
    const [productsLoading, setProductsLoading] = useState(false);
    const [productsHasMore, setProductsHasMore] = useState(false);
    const [productsLoadingMore, setProductsLoadingMore] = useState(false);
    const [customers, setCustomers] = useState([]);
    const [customerId, setCustomerId] = useState("");
    const [paymentMethods, setPaymentMethods] = useState([]);
    const [paymentMethodId, setPaymentMethodId] = useState("");
    const [paymentReference, setPaymentReference] = useState("");
    const [appliedVouchers, setAppliedVouchers] = useState([]);
    const [appliedPromotions, setAppliedPromotions] = useState([]);
    const [barcode, setBarcode] = useState("");
    const [scanNotice, setScanNotice] = useState("");
    const [search, setSearch] = useState("");
    const [paidAmount, setPaidAmount] = useState("");
    const [errorMessage, setErrorMessage] = useState("");
    const [isSubmitting, setIsSubmitting] = useState(false);
    // Guard sinkron: state isSubmitting baru berubah setelah render, sehingga klik ganda / F10 ditahan
    // masih bisa lolos dan mengirim 2 request sekaligus.
    const submitLockRef = useRef(false);
    const [completedSale, setCompletedSale] = useState(null);
    const [isPrintingReceipt, setIsPrintingReceipt] = useState(false);
    const [selectedCartProductId, setSelectedCartProductId] = useState(null);
    const [productModalOpen, setProductModalOpen] = useState(false);
    const [paymentModalOpen, setPaymentModalOpen] = useState(false);
    const [reprintModalOpen, setReprintModalOpen] = useState(false);
    // Kresek (F9): daftar aktif dari Master Kresek, pilihan kasir {id: qty}. Tanpa stok; harga final dihitung server.
    const [kresekOptions, setKresekOptions] = useState([]);
    const [kresekSelection, setKresekSelection] = useState({});
    const [kresekModalOpen, setKresekModalOpen] = useState(false);
    // Cashback (Alt+C): qty lembar + total nominal, mengurangi total seperti voucher. Batas dicek lagi di server.
    const [cashback, setCashback] = useState({ qty: 0, total: 0 });
    const [cashbackModalOpen, setCashbackModalOpen] = useState(false);
    const barcodeRef = useRef(null);
    const searchRef = useRef(null);
    // Refresh keranjang (GET /cart) dijalankan satu per satu: bila masih ada yang berjalan, permintaan baru
    // hanya disimpan (yang terbaru saja) dan dijalankan setelah yang berjalan selesai. Mencegah request
    // menumpuk saat scan cepat, dan respons lama tidak lagi menimpa data yang lebih baru.
    const cartInFlightRef = useRef(false);
    const cartPendingRef = useRef(null);
    // Item yang terakhir di-scan / ditambahkan ({ id, tick }) untuk highlight baris di keranjang.
    // scanMarkerRef menyimpan id sampai data keranjang terbaru (yang sudah memuat item itu) tiba.
    const [lastScan, setLastScan] = useState(null);
    const scanMarkerRef = useRef(null);
    const voucherRef = useRef(null);
    const customerRef = useRef(null);
    const paymentMethodRef = useRef(null);
    const paymentReferenceRef = useRef(null);
    const cartTableRef = useRef(null);
    const promotionTableRef = useRef(null);
    const productsRequestRef = useRef(null);
    const productSearchTimerRef = useRef(null);
    const productsMoreRequestRef = useRef(null);
    const productsPageRef = useRef(1);
    const productsTermRef = useRef("");
    const loadingMoreRef = useRef(false);

    const getBaseSubtotal = (items = cart) => items.reduce(
        (sum, item) => sum + Number(item.cashier_base_subtotal ?? item.cashier_subtotal ?? (Number(item.pivot.qty || 0) * Number(item.harga_jual || 0))), 0
    );

    const getSubtotal = (items = cart) => items.reduce(
        (sum, item) => sum + Number(item.cashier_subtotal ?? (Number(item.pivot.qty || 0) * Number(item.harga_jual || 0))), 0
    );

    const getPromotionTotal = (items = cart) => items.reduce(
        (sum, item) => sum + Number(item.cashier_promotion_discount || 0), 0
    );

    const getAppliedPromotionNames = (items = cart) => [...new Set(
        items.flatMap((item) => item.cashier_promotions || [])
    )];

    const discountAmount = (base, voucher) => {
        if (base < Number(voucher.min_purchase || 0)) return 0;
        const type = String(voucher.type || "").trim().toLowerCase();
        let amount = type === "percentage"
            ? Math.round(base * Math.min(100, Number(voucher.value || 0)) / 100)
            : Math.round(Number(voucher.value || 0));
        if (voucher.max_discount_amount !== null && voucher.max_discount_amount !== undefined) {
            amount = Math.min(amount, Number(voucher.max_discount_amount));
        }
        return Math.max(0, Math.min(base, amount));
    };

    const getVoucherBreakdown = () => {
        // Alokasi voucher memakai urutan masuk keranjang (cart_seq) agar sama dengan server, walau tampilan terbaru di atas.
        const ordered = [...cart].sort((a, b) => Number(a.cart_seq ?? 0) - Number(b.cart_seq ?? 0));
        const lineBalances = ordered.map((item) => Number(item.cashier_subtotal ?? (Number(item.pivot.qty || 0) * Number(item.harga_jual || 0))));
        return appliedVouchers.map((voucher) => {
            const scopedProductIds = Array.isArray(voucher.product_ids) && voucher.product_ids.length
                ? voucher.product_ids.map(Number)
                : null;
            const eligibleIndexes = ordered.map((item, index) => ({ item, index }))
                .filter(({ item, index }) => {
                    const productAllowed = scopedProductIds
                        ? scopedProductIds.includes(Number(item.id))
                        : (voucher.product_id === null || voucher.product_id === undefined || Number(voucher.product_id) === Number(item.id));
                    return productAllowed && lineBalances[index] > 0;
                })
                .map(({ index }) => index);
            const base = eligibleIndexes.reduce((sum, index) => sum + lineBalances[index], 0);
            const amount = discountAmount(base, voucher);
            let remaining = amount;
            eligibleIndexes.forEach((index, position) => {
                const reduction = position === eligibleIndexes.length - 1
                    ? Math.min(lineBalances[index], remaining)
                    : Math.min(lineBalances[index], Math.round(amount * lineBalances[index] / Math.max(1, base)));
                lineBalances[index] -= reduction;
                remaining -= reduction;
            });
            return { ...voucher, amount };
        });
    };

    const voucherBreakdown = getVoucherBreakdown();
    const voucherTotal = voucherBreakdown.reduce((sum, voucher) => sum + voucher.amount, 0);
    // Cashback dipotong setelah promo + voucher; tidak boleh melebihi total belanja (subtotal - voucher).
    // Bila isi keranjang berubah sehingga batas turun, nominal otomatis ikut dibatasi (sama dengan yang dikirim ke server).
    const cashbackMax = Math.max(0, Math.round(getSubtotal() - voucherTotal));
    const cashbackTotal = Math.min(Math.max(0, Math.round(Number(cashback.total) || 0)), cashbackMax);
    const cashbackQty = cashbackTotal > 0 ? Math.max(1, Number(cashback.qty) || 1) : 0;
    // Kresek ditambahkan setelah voucher (tidak ikut dasar voucher), sama dengan CashierSaleService.
    const kresekTotal = kresekOptions.reduce((sum, item) => sum + (kresekSelection[item.id] ? Math.round(Number(item.price || 0) * kresekSelection[item.id]) : 0), 0);
    const kresekPieces = kresekOptions.reduce((sum, item) => sum + (kresekSelection[item.id] || 0), 0);
    const kresekSummary = kresekOptions.filter((item) => kresekSelection[item.id]).map((item) => `${item.name} x${kresekSelection[item.id]}`).join("\n");
    // Tidak ada pembulatan total (sama dengan CashierSaleService): grand total = subtotal - voucher - cashback + kresek.
    const grandTotal = Math.round(Math.max(0, getSubtotal() - voucherTotal - cashbackTotal)) + kresekTotal;

    const loadCart = (promotionCodes = appliedPromotions.map((promotion) => promotion.code)) => {
        if (cartInFlightRef.current) {
            cartPendingRef.current = promotionCodes;
            return;
        }

        cartInFlightRef.current = true;
        const params = new URLSearchParams({ outlet_id: outlet.id });
        promotionCodes.forEach((code) => params.append("promotion_codes[]", code));
        axios.get("/cart?" + params.toString()).then((response) => {
            setCart(response.data || []);
            setPaidAmount((current) => current === "" ? "" : current);
            // Highlight baru dipicu setelah keranjang terbaru tiba. Bila masih ada refresh lain yang antre
            // (scan lebih baru), tunggu respons refresh itu supaya yang di-highlight pasti sudah ada di data.
            if (cartPendingRef.current === null && scanMarkerRef.current !== null) {
                const scannedId = scanMarkerRef.current;
                scanMarkerRef.current = null;
                setLastScan({ id: scannedId, tick: Date.now() });
            }
        }).catch((error) => setErrorMessage(error.response?.data?.message || "Gagal memuat keranjang."))
            .finally(() => {
                cartInFlightRef.current = false;
                const pending = cartPendingRef.current;
                if (pending) {
                    cartPendingRef.current = null;
                    loadCart(pending);
                }
            });
    };

    // Hentikan pemuatan halaman berikutnya (dipanggil tiap pencarian baru / daftar dikosongkan).
    const resetMoreProducts = () => {
        productsMoreRequestRef.current?.abort();
        productsMoreRequestRef.current = null;
        loadingMoreRef.current = false;
        setProductsLoadingMore(false);
        setProductsHasMore(false);
    };

    const loadProducts = (term = "", immediate = false) => {
        const fetchProducts = () => {
            if (!outletProductsUrl) {
                setProducts([]);
                setProductsLoading(false);
                setErrorMessage("Outlet kasir tidak ditemukan.");
                return;
            }

            productsRequestRef.current?.abort();
            resetMoreProducts();
            const controller = new AbortController();
            productsRequestRef.current = controller;
            const params = new URLSearchParams({ status_produk: "all", compact: "1" });
            const normalizedTerm = String(term || "").trim();
            if (normalizedTerm) params.set("search", normalizedTerm);
            productsTermRef.current = normalizedTerm;
            productsPageRef.current = 1;

            setProducts([]);
            setProductsLoading(true);
            axios.get(`${outletProductsUrl}?${params.toString()}`, {
                headers: { Accept: "application/json" },
                signal: controller.signal,
            })
                .then((response) => {
                    if (productsRequestRef.current !== controller) return;
                    setProducts(Array.isArray(response.data?.data) ? response.data.data : []);
                    const meta = response.data?.meta || {};
                    const currentPage = Number(meta.current_page || 1);
                    productsPageRef.current = currentPage;
                    setProductsHasMore(currentPage < Number(meta.last_page || 1));
                })
                .catch((error) => {
                    if (axios.isCancel(error) || error.code === "ERR_CANCELED") return;
                    setErrorMessage("Gagal memuat produk outlet.");
                })
                .finally(() => {
                    if (productsRequestRef.current === controller) {
                        productsRequestRef.current = null;
                        setProductsLoading(false);
                    }
                });
        };

        window.clearTimeout(productSearchTimerRef.current);

        // Daftar produk hanya diisi bila ada pencarian (>= MIN_PRODUCT_SEARCH_LENGTH karakter).
        // Lebih pendek: batalkan request yang berjalan dan kosongkan daftar, tidak ada daftar default.
        if (String(term || "").trim().length < MIN_PRODUCT_SEARCH_LENGTH) {
            productsRequestRef.current?.abort();
            productsRequestRef.current = null;
            productsTermRef.current = "";
            resetMoreProducts();
            setProducts([]);
            setProductsLoading(false);
            return;
        }

        resetMoreProducts();
        setProducts([]);
        setProductsLoading(true);
        if (immediate) {
            fetchProducts();
            return;
        }
        // Debounce 450 ms: tidak mengirim request di tiap ketikan.
        productSearchTimerRef.current = window.setTimeout(fetchProducts, 450);
    };

    // Halaman berikutnya hasil pencarian yang sama (server selalu 10 baris per halaman), ditambahkan ke daftar.
    const loadMoreProducts = () => {
        const term = productsTermRef.current;
        if (!outletProductsUrl || !term || !productsHasMore || productsLoading || loadingMoreRef.current) return;

        const nextPage = productsPageRef.current + 1;
        loadingMoreRef.current = true;
        setProductsLoadingMore(true);
        const controller = new AbortController();
        productsMoreRequestRef.current = controller;
        const params = new URLSearchParams({ status_produk: "all", compact: "1", search: term, page: String(nextPage) });

        axios.get(`${outletProductsUrl}?${params.toString()}`, {
            headers: { Accept: "application/json" },
            signal: controller.signal,
        })
            .then((response) => {
                if (productsMoreRequestRef.current !== controller) return;
                const rows = Array.isArray(response.data?.data) ? response.data.data : [];
                const meta = response.data?.meta || {};
                const currentPage = Number(meta.current_page || nextPage);
                productsPageRef.current = currentPage;
                setProductsHasMore(rows.length > 0 && currentPage < Number(meta.last_page || currentPage));
                setProducts((current) => {
                    const seen = new Set(current.map((item) => item.id));
                    return [...current, ...rows.filter((item) => !seen.has(item.id))];
                });
            })
            .catch((error) => {
                if (axios.isCancel(error) || error.code === "ERR_CANCELED") return;
                setProductsHasMore(false);
                setErrorMessage("Gagal memuat produk berikutnya.");
            })
            .finally(() => {
                if (productsMoreRequestRef.current === controller) {
                    productsMoreRequestRef.current = null;
                    loadingMoreRef.current = false;
                    setProductsLoadingMore(false);
                }
            });
    };

    const loadCustomers = () => {
        axios.get("/customer", { headers: { Accept: "application/json" } })
            .then((response) => {
                const values = response.data || [];
                setCustomers(values);
            });
    };

    const loadPaymentMethods = () => {
        axios.get("/payment", { headers: { Accept: "application/json" } })
            .then((response) => setPaymentMethods(response.data || []));
    };

    const loadKreseks = () => {
        axios.get("/kresek/active", { headers: { Accept: "application/json" } })
            .then((response) => {
                const values = Array.isArray(response.data) ? response.data : [];
                setKresekOptions(values);
                // Buang pilihan yang kreseknya sudah tidak aktif.
                setKresekSelection((current) => Object.fromEntries(Object.entries(current).filter(([id]) => values.some((item) => String(item.id) === String(id)))));
            })
            .catch(() => setKresekOptions([]));
    };

    const syncPromotions = (promotions) => {
        const nextPromotions = promotions || [];
        setAppliedPromotions(nextPromotions);
        loadCart(nextPromotions.map((promotion) => promotion.code));
    };

    useEffect(() => {
        loadCart();
        loadCustomers();
        loadPaymentMethods();
        loadKreseks();
        const focusTimer = setTimeout(() => barcodeRef.current?.focus(), 100);
        return () => {
            clearTimeout(focusTimer);
            window.clearTimeout(productSearchTimerRef.current);
            productsRequestRef.current?.abort();
            productsMoreRequestRef.current?.abort();
        };
    }, []);

    const addToCart = (value) => {
        const code = String(value || "").trim();
        const localProduct = products.find((item) => item.barcode === code || item.code === code);
        const productRequest = localProduct
            ? Promise.resolve(localProduct)
            : axios.get(`${outletProductsUrl}?` + new URLSearchParams({ search: code, status_produk: "all", compact: "1", scan: "1" }), {
                headers: { Accept: "application/json" },
            })
                .then((response) => (response.data.data || []).find((item) => item.barcode === code || item.code === code));

        productRequest.then((product) => {
            if (!product) {
                // Bukan produk: kode lama (mis. "VCR-...") atau kode promo masih bisa berupa voucher/promo.
                scanVoucher(code, "Barcode produk / voucher tidak ditemukan.");
                return;
            }

            axios.post("/cart", { barcode: product.barcode || product.code, outlet_id: outlet.id })
                .then(() => {
                    setBarcode("");
                    setErrorMessage("");
                    scanMarkerRef.current = product.id ?? null;
                    loadCart();
                    barcodeRef.current?.focus();
                })
                .catch((error) => setErrorMessage(error.response?.data?.message || "Produk tidak dapat ditambahkan."));
        }).catch(() => setErrorMessage("Barcode tidak ditemukan pada stok outlet."));
    };

    // Scan kode voucher (VCRL...) atau kode promo: cek ke server lalu pasang ke transaksi.
    const scanVoucher = (value, notFoundMessage = "") => {
        const code = String(value || "").trim().toUpperCase();
        if (!code) return;

        axios.get("/voucher/lookup", { params: { code, outlet_id: outlet.id }, headers: { Accept: "application/json" } })
            .then((response) => {
                const result = response.data;
                setBarcode("");
                if (result.kind === "promotion") {
                    const already = appliedPromotions.some((item) => item.code === result.code);
                    addPromotion(result);
                    setScanNotice(already ? "" : "Promo " + result.code + " dipasang.");
                } else {
                    const already = appliedVouchers.some((item) => item.code === result.code);
                    addVoucher(result);
                    setScanNotice(already ? "" : "Voucher " + result.code + " dipasang.");
                }
                barcodeRef.current?.focus();
            })
            .catch((error) => {
                setScanNotice("");
                setBarcode("");
                setErrorMessage(
                    (error.response?.status === 404 && notFoundMessage)
                    || error.response?.data?.message
                    || "Voucher tidak dapat digunakan."
                );
                barcodeRef.current?.focus();
            });
    };

    const handleScanBarcode = (event) => {
        event.preventDefault();
        const code = barcode.trim();
        if (!code) return;
        setScanNotice("");
        setErrorMessage("");
        if (isVoucherCode(code)) scanVoucher(code);
        else addToCart(code);
    };

    const updateCart = (productId, quantity) => {
        axios.post("/cart-change-qty", { product_id: productId, qty: quantity, outlet_id: outlet.id })
            .then(() => loadCart())
            .catch((error) => setErrorMessage(error.response?.data?.message || "Quantity melebihi stok outlet."));
    };

    const deleteCartItem = (productId) => {
        axios.post("/cart/destroy", { product_id: productId, outlet_id: outlet.id })
            .then(() => {
                loadCart();
                barcodeRef.current?.focus();
            });
    };

    const emptyCart = () => {
        axios.post("/cart-empty", { _method: "DELETE", outlet_id: outlet.id })
            .then(() => {
                setCart([]);
                setLastScan(null);
            });
    };

    const holdTransaction = () => {
        if (!cart.length) return;
        const name = window.prompt("Nama transaksi hold:");
        if (!name) return;
        axios.post("/wishlist-pos", {
            cart,
            outlet_id: outlet.id,
            customer_id: customerId || null,
            name,
        }).then(() => {
            setCart([]);
            setLastScan(null);
            setAppliedVouchers([]);
            setErrorMessage("");
            barcodeRef.current?.focus();
        }).catch((error) => setErrorMessage(error.response?.data?.message || "Transaksi tidak dapat di-hold."));
    };

    const recallTransaction = () => {
        axios.get("/wishlist-pos/" + outlet.id, { headers: { Accept: "application/json" } })
            .then((response) => {
                const holds = response.data || {};
                const names = Object.keys(holds);
                if (!names.length) {
                    setErrorMessage("Tidak ada transaksi hold.");
                    return;
                }
                const name = window.prompt("Pilih nama hold:\n" + names.join("\n"), names[0]);
                if (!name || !holds[name]) return;
                const customerGroups = holds[name];
                const customerIds = Object.keys(customerGroups);
                const customer = customerIds.length === 1
                    ? customerIds[0]
                    : window.prompt("ID customer (kosong untuk Umum):", customerIds[0] || "");
                axios.post("/wishlist/move-to-cart", {
                    name,
                    customer_id: customer || null,
                    outlet_id: outlet.id,
                }).then(() => {
                    setCustomerId(customer || "");
                    setAppliedVouchers([]);
                    setLastScan(null);
                    loadCart([]);
                    barcodeRef.current?.focus();
                });
            })
            .catch((error) => setErrorMessage(error.response?.data?.message || "Transaksi hold tidak dapat dimuat."));
    };

    const addVoucher = (voucher) => {
        if (appliedVouchers.some((item) => item.code === voucher.code)) {
            setErrorMessage("Voucher tersebut sudah ada di transaksi.");
            return;
        }
        setAppliedVouchers((current) => [...current, voucher]);
        setErrorMessage("");
    };

    const removeVoucher = (code) => {
        setAppliedVouchers((current) => current.filter((voucher) => voucher.code !== code));
    };

    const addPromotion = (promotion) => {
        if (appliedPromotions.some((item) => item.code === promotion.code)) {
            setErrorMessage("Promo tersebut sudah dipilih di transaksi.");
            return;
        }
        const nextPromotions = [...appliedPromotions, promotion];
        setAppliedPromotions(nextPromotions);
        setErrorMessage("");
        loadCart(nextPromotions.map((item) => item.code));
    };

    const removePromotion = (code) => {
        const nextPromotions = appliedPromotions.filter((promotion) => promotion.code !== code);
        setAppliedPromotions(nextPromotions);
        setErrorMessage("");
        loadCart(nextPromotions.map((item) => item.code));
    };

    const resetCheckoutState = () => {
        setCart([]);
        setLastScan(null);
        setAppliedVouchers([]);
        setAppliedPromotions([]);
        setCustomerId("");
        setPaymentMethodId("");
        setPaymentReference("");
        setPaidAmount("");
        setBarcode("");
        setSelectedCartProductId(null);
        setCompletedSale(null);
        setKresekSelection({});
        setCashback({ qty: 0, total: 0 });
        setErrorMessage("");
        barcodeRef.current?.focus();
    };

    // Ctrl+Enter / Cmd+Enter, F10, atau tombol Bayar: buka pop up pembayaran (metode, nominal, kembalian).
    const openPaymentModal = () => {
        if (submitLockRef.current || isSubmitting || completedSale) return;
        if (!cart.length) {
            setErrorMessage("Keranjang masih kosong.");
            return;
        }
        setErrorMessage("");
        setPaymentModalOpen(true);
    };

    // F9 / tombol Kresek: pilih kantong plastik (centang + qty). Daftar dimuat ulang tiap dibuka supaya
    // perubahan Master Kresek langsung terlihat.
    const openKresekModal = () => {
        if (submitLockRef.current || isSubmitting || completedSale) return;
        setProductModalOpen(false);
        loadKreseks();
        setKresekModalOpen(true);
    };

    // Alt+C / tombol Cashback: isi qty + nominal cashback (butuh isi keranjang untuk menentukan batas nominal).
    const openCashbackModal = () => {
        if (submitLockRef.current || isSubmitting || completedSale) return;
        if (!cart.length) {
            setErrorMessage("Keranjang masih kosong.");
            return;
        }
        setErrorMessage("");
        setProductModalOpen(false);
        setCashbackModalOpen(true);
    };

    // Dipanggil PaymentModal saat Enter: simpan penjualan lalu langsung buka nota untuk dicetak otomatis.
    // Mengembalikan Promise; bila ditolak, pesan errornya tampil di pop up pembayaran.
    const submitSale = ({ paidValue, methodId, methodName, reference }) => {
        if (submitLockRef.current) return Promise.reject(new Error("Transaksi sedang diproses."));

        const isCash = !methodId || /tunai|cash/i.test(methodName || "Tunai");

        submitLockRef.current = true;
        setIsSubmitting(true);
        return axios.post("/penjualan", {
            outlet_id: outlet.id,
            customer_id: customerId || null,
            paid_amount: paidValue,
            payment_method_id: methodId || null,
            payment_method_name: methodName || "Tunai",
            payment_reference: SHOW_PAYMENT_REFERENCE && !isCash ? reference || null : null,
            voucher_codes: appliedVouchers.map((voucher) => voucher.code),
            cashback_qty: cashbackQty,
            cashback_total: cashbackTotal,
            promotion_codes: appliedPromotions.map((promotion) => promotion.code),
            kreseks: Object.entries(kresekSelection).map(([id, qty]) => ({ id: Number(id), qty: Number(qty) })),
        }).then((response) => {
            window.localStorage.setItem("last-pos-sale", response.data.order.id);
            const sale = {
                code: response.data.order.code,
                print: response.data.print,
            };
            setCompletedSale(sale);
            // Kunci tetap aktif: halaman segera berpindah ke nota, jadi tidak boleh ada submit kedua.
            if (sale.print) {
                printCompletedSale(sale.print);
            } else {
                window.location.reload();
            }
        }, (error) => {
            submitLockRef.current = false;
            setIsSubmitting(false);
            const errors = error.response?.data?.errors;
            throw new Error(
                (errors && Object.values(errors).flat().join(" "))
                || error.response?.data?.message
                || "Checkout gagal."
            );
        });
    };

    const printCompletedSale = (printUrl) => {
        if (!printUrl || isPrintingReceipt) return;

        setIsPrintingReceipt(true);
        // Pakai halaman struk yang sama persis dengan reprint (/penjualan/{id}/print)
        // dalam mode auto: halaman itu memanggil dialog print setelah selesai dimuat,
        // lalu kembali ke kasir setelah dicetak atau dibatalkan. Hanya path yang dipakai
        // supaya tetap satu origin/sesi dengan halaman kasir.
        const url = new URL(printUrl, window.location.origin);
        url.searchParams.set("auto", "1");
        window.location.href = url.pathname + url.search;
    };

    useEffect(() => {
        const shortcut = (event) => {
            // Saat pop up pembayaran / reprint terbuka, tombol ditangani pop up itu sendiri.
            if (paymentModalOpen || reprintModalOpen || kresekModalOpen || cashbackModalOpen) return;
            const typing = ["INPUT", "SELECT", "TEXTAREA"].includes(document.activeElement?.tagName);
            if (event.key === "F3") { event.preventDefault(); barcodeRef.current?.focus(); }
            if (event.key === "F2") {
                event.preventDefault();
                setProductModalOpen(true);
                loadProducts(search, true);
                window.setTimeout(() => searchRef.current?.focus(), 0);
            }
            if (event.key === "F1") { event.preventDefault(); customerRef.current?.focus(); }
            if (event.key === "F4") {
                // Reprint: pop up cari nomor penjualan (nota dicetak dengan tulisan REPRINT).
                event.preventDefault();
                setProductModalOpen(false);
                setReprintModalOpen(true);
            }
            if ((event.ctrlKey || event.metaKey) && event.key === "Enter") { event.preventDefault(); openPaymentModal(); return; }
            if (event.key === "F5") { event.preventDefault(); cartTableRef.current?.focusFirstRow(); }
            if (event.key === "F6") { event.preventDefault(); promotionTableRef.current?.open(); }
            if (event.key === "F7") { event.preventDefault(); paymentMethodRef.current?.focus(); }
            if (event.key === "F8") { event.preventDefault(); voucherRef.current?.focus(); }
            if (event.key === "F9") { event.preventDefault(); openKresekModal(); }
            // Alt+C (event.code: tetap benar di Mac walau Option+C menghasilkan simbol lain).
            if (event.altKey && !event.ctrlKey && !event.metaKey && event.code === "KeyC") { event.preventDefault(); openCashbackModal(); }
            if (event.key === "F10") { event.preventDefault(); openPaymentModal(); }
            if (event.ctrlKey && event.key.toLowerCase() === "h") { event.preventDefault(); holdTransaction(); }
            if (event.ctrlKey && event.key.toLowerCase() === "l") { event.preventDefault(); recallTransaction(); }
            if (event.ctrlKey && event.key.toLowerCase() === "p") {
                const lastSale = window.localStorage.getItem("last-pos-sale");
                if (lastSale) { event.preventDefault(); window.location.href = "/penjualan/" + lastSale + "/print"; }
            }
            if (event.ctrlKey && ["Backspace", "Delete"].includes(event.key) && !typing && cart.length) {
                event.preventDefault();
                // Item terbaru sekarang di paling atas (index 0).
                deleteCartItem(cart[0].id);
            }
            if (!typing && event.key === "+" && selectedCartProductId) {
                const item = cart.find((value) => value.id === selectedCartProductId);
                if (item) updateCart(item.id, Number(item.pivot.qty) + 1);
            }
            if (!typing && event.key === "-" && selectedCartProductId) {
                const item = cart.find((value) => value.id === selectedCartProductId);
                if (item) item.pivot.qty > 1 ? updateCart(item.id, Number(item.pivot.qty) - 1) : deleteCartItem(item.id);
            }
            if (!typing && event.key === "Delete" && selectedCartProductId) deleteCartItem(selectedCartProductId);
            if (event.key === "Escape") {
                setProductModalOpen(false);
                barcodeRef.current?.focus();
            }
        };
        window.addEventListener("keydown", shortcut);
        return () => window.removeEventListener("keydown", shortcut);
    }, [cart, paidAmount, grandTotal, appliedVouchers, appliedPromotions, selectedCartProductId, paymentReference, paymentMethodId, isSubmitting, completedSale, search, paymentModalOpen, reprintModalOpen, kresekModalOpen, kresekOptions, kresekSelection, cashbackModalOpen, cashback]);

    return (
        <div className="row pos-cashier-layout">
            <ProductSearchModal
                open={productModalOpen}
                inputRef={searchRef}
                search={search}
                onSearch={(term) => {
                    setSearch(term);
                    loadProducts(term);
                }}
                products={products}
                productsLoading={productsLoading}
                productsHasMore={productsHasMore}
                productsLoadingMore={productsLoadingMore}
                onLoadMore={loadMoreProducts}
                onAddProduct={(value) => {
                    setProductModalOpen(false);
                    addToCart(value);
                }}
                onClose={() => setProductModalOpen(false)}
            />
            <ReprintModal
                open={reprintModalOpen}
                outletId={outlet.id}
                onClose={() => {
                    setReprintModalOpen(false);
                    window.setTimeout(() => barcodeRef.current?.focus(), 0);
                }}
            />
            <KresekModal
                open={kresekModalOpen}
                options={kresekOptions}
                selection={kresekSelection}
                onChange={setKresekSelection}
                onClose={() => {
                    setKresekModalOpen(false);
                    window.setTimeout(() => barcodeRef.current?.focus(), 0);
                }}
            />
            <CashbackModal
                open={cashbackModalOpen}
                maxAmount={cashbackMax}
                value={{ qty: cashbackQty, total: cashbackTotal }}
                onSave={(next) => {
                    setCashback(next);
                    setCashbackModalOpen(false);
                    window.setTimeout(() => barcodeRef.current?.focus(), 0);
                }}
                onClose={() => {
                    setCashbackModalOpen(false);
                    window.setTimeout(() => barcodeRef.current?.focus(), 0);
                }}
            />
            <PaymentModal
                feeBase={Math.round(getSubtotal()) + kresekTotal}
                open={paymentModalOpen}
                grandTotal={grandTotal}
                paymentMethods={paymentMethods}
                initialMethodId={paymentMethodId}
                initialReference={paymentReference}
                initialPaid={paidAmount}
                onConfirm={submitSale}
                onClose={() => {
                    setPaymentModalOpen(false);
                    window.setTimeout(() => barcodeRef.current?.focus(), 0);
                }}
            />
            <div className="col-md-12 pos-cashier-column">
                <Barcodes
                    barcode={barcode}
                    handleScanBarcode={handleScanBarcode}
                    handleOnChangeBarcode={(event) => setBarcode(event.target.value)}
                    inputRef={barcodeRef}
                    notice={scanNotice}
                />
                <div className="pos-cashier-details">
                    <CartTable
                        cart={cart}
                        getBaseSubtotal={getBaseSubtotal}
                        getSubtotal={getSubtotal}
                        promotionTotal={getPromotionTotal()}
                        voucherBreakdown={voucherBreakdown}
                        voucherTotal={voucherTotal}
                        grandTotal={grandTotal}
                        kresekTotal={kresekTotal}
                        kresekPieces={kresekPieces}
                        kresekSummary={kresekSummary}
                        onOpenKresek={openKresekModal}
                        cashbackQty={cashbackQty}
                        cashbackTotal={cashbackTotal}
                        onOpenCashback={openCashbackModal}
                        customers={customers}
                        customerId={customerId}
                        setCustomerId={setCustomerId}
                        customerInputRef={customerRef}
                        paidAmount={paidAmount}
                        setPaidAmount={setPaidAmount}
                        paymentMethods={paymentMethods}
                        paymentMethodId={paymentMethodId}
                        setPaymentMethodId={setPaymentMethodId}
                        paymentReference={paymentReference}
                        setPaymentReference={setPaymentReference}
                        paymentMethodInputRef={paymentMethodRef}
                        paymentReferenceInputRef={paymentReferenceRef}
                        voucherInputRef={voucherRef}
                        outletId={outlet.id}
                        appliedVouchers={appliedVouchers}
                        onAddVoucher={addVoucher}
                        onRemoveVoucher={removeVoucher}
                        appliedPromotions={appliedPromotions}
                        onAddPromotion={addPromotion}
                        onRemovePromotion={removePromotion}
                        selectedProducts={cart.map((item) => ({
                            id: item.id,
                            qty: Number(item.pivot?.qty || 0),
                            baseSubtotal: Number(item.cashier_base_subtotal || 0),
                            promotionBreakdown: item.cashier_promotion_breakdown || [],
                        }))}
                        appliedPromotionNames={getAppliedPromotionNames()}
                        promotionTableRef={promotionTableRef}
                        handleChangeQty={(productId, value) => {
                            const qty = Number.parseInt(value, 10);
                            if (Number.isInteger(qty) && qty >= 1) updateCart(productId, qty);
                        }}
                        handleClickIncrease={(productId) => {
                            const item = cart.find((value) => value.id === productId);
                            if (item) updateCart(productId, Number(item.pivot.qty) + 1);
                        }}
                        handleClickDecrease={(productId) => {
                            const item = cart.find((value) => value.id === productId);
                            if (item && Number(item.pivot.qty) > 1) updateCart(productId, Number(item.pivot.qty) - 1);
                            else deleteCartItem(productId);
                        }}
                        handleClickDelete={deleteCartItem}
                        handleEmptyCart={emptyCart}
                        handleSubmit={openPaymentModal}
                        isSubmitting={isSubmitting}
                        errorMessage={errorMessage}
                        selectedCartProductId={selectedCartProductId}
                        setSelectedCartProductId={setSelectedCartProductId}
                        cartTableRef={cartTableRef}
                        lastScan={lastScan}
                        onSyncPromotions={syncPromotions}
                    />
                </div>
            </div>
        </div>
    );
};

export default Cart;

if (document.getElementById("cart")) {
    createRoot(document.getElementById("cart")).render(<Cart />);
}