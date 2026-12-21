<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Catálogo · {{ $store->name }}</title>
    <meta property="og:title" content="Catálogo disponible · {{ $store->name }}">
    <meta property="og:description" content="Explora nuestras prendas disponibles con fotos, precios y stock en vivo. Agrega tus favoritas a tu lista y envíala por WhatsApp.">
    @if($ogImage)
        <meta property="og:image" content="{{ $ogImage }}">
    @endif
    <meta name="theme-color" content="#fbf6ee">
    <style>
        :root {
            --bg: #fbf6ee;
            --surface: #ffffff;
            --pill-bg: #f3ebe0;
            --border: #eadfce;
            --text: #221911;
            --muted: #7a6b5c;
            --gold: #b08943;
            --gold-dark: #8c6a2c;
            --gold-soft: #f7efe2;
            --dark: #23180f;
            --green: #22c55e;
            --green-dark: #16a34a;
            --ok: #15803d;
            --low: #b45309;
            --out: #b91c1c;
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; max-width: 100%; overflow-x: hidden; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            padding-bottom: 100px;
            -webkit-font-smoothing: antialiased;
        }

        /* Header */
        .topbar {
            position: sticky;
            top: 0;
            z-index: 30;
            background: rgba(251, 246, 238, 0.94);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid var(--border);
            padding: 11px 16px;
        }
        .topbar-inner {
            max-width: 1160px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            text-decoration: none;
            color: inherit;
            cursor: pointer;
        }
        .brand img {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            object-fit: cover;
            border: 1px solid var(--border);
            flex-shrink: 0;
            background: #fff;
        }
        .brand-mark {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: var(--dark);
            color: #fff;
            font-weight: 800;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            font-size: 1.05rem;
        }
        .brand-text { min-width: 0; }
        .brand h1 {
            margin: 0;
            font-size: 1.02rem;
            line-height: 1.2;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            letter-spacing: -0.01em;
        }
        .brand small { color: var(--muted); font-size: 0.76rem; display: block; }
        .header-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
        .btn-cart-top {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            border: 1.5px solid var(--gold);
            background: #fff;
            color: var(--text);
            border-radius: 999px;
            padding: 8px 14px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.16s ease;
        }
        .btn-cart-top:hover { background: var(--gold-soft); }
        .btn-cart-top.has-items {
            background: var(--dark);
            border-color: var(--dark);
            color: #fff;
        }
        .cart-count-pill {
            display: inline-grid;
            place-items: center;
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            border-radius: 999px;
            background: var(--gold);
            color: #fff;
            font-size: 0.72rem;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
        }
        .wa-pill {
            background: #e8f8ee;
            color: #166534;
            border: 1px solid #c3ebd0;
            font-weight: 700;
            font-size: 0.78rem;
            padding: 8px 12px;
            border-radius: 999px;
            white-space: nowrap;
            text-decoration: none;
        }
        @media (max-width: 560px) {
            .wa-pill { display: none; }
            .brand small { display: none; }
        }

        /* Layout container */
        .wrap { max-width: 1160px; margin: 0 auto; padding: 16px 14px 30px; }

        /* Deposit notice */
        .deposit-banner {
            background: #fff9ec;
            border: 1px solid #ecd8ad;
            color: #6b4e1b;
            border-radius: 14px;
            padding: 11px 14px;
            font-size: 0.84rem;
            line-height: 1.45;
            margin-bottom: 14px;
        }
        .deposit-banner strong { color: #543b10; }

        /* Filter controls */
        .controls { display: flex; flex-direction: column; gap: 10px; margin-bottom: 18px; }
        .search-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        .search-row input[type="search"] {
            flex: 1 1 220px;
            min-width: 0;
            padding: 11px 14px;
            border-radius: 12px;
            border: 1px solid var(--border);
            font-size: 0.94rem;
            background: #fff;
            color: var(--text);
            outline: none;
        }
        .search-row input[type="search"]:focus { border-color: var(--gold); box-shadow: 0 0 0 3px rgba(176, 137, 67, 0.14); }
        .toggle-stock {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-size: 0.84rem;
            font-weight: 700;
            color: #4f4133;
            white-space: nowrap;
            cursor: pointer;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 10px 14px;
            user-select: none;
        }
        .toggle-stock input[type="checkbox"] {
            flex: 0 0 auto;
            width: 17px;
            height: 17px;
            margin: 0;
            accent-color: var(--dark);
            cursor: pointer;
        }
        .chips { display: flex; gap: 7px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: none; }
        .chips::-webkit-scrollbar { display: none; }
        .chip {
            border: 1px solid var(--border);
            background: #fff;
            color: var(--muted);
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .chip.active {
            background: var(--dark);
            border-color: var(--dark);
            color: #fff;
        }

        /* Product Grid */
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        @media (min-width: 680px) { .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; } }
        @media (min-width: 980px) { .grid { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 18px; } }

        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            box-shadow: 0 3px 14px rgba(72, 52, 26, 0.05);
            transition: transform 0.16s ease, box-shadow 0.16s ease;
        }
        .card:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(72, 52, 26, 0.09); }
        .card.soldout { opacity: 0.62; }

        .photo-box {
            position: relative;
            aspect-ratio: 4/5;
            background: #f5efe6;
            overflow: hidden;
            cursor: pointer;
        }
        .photo-box img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .photo-placeholder {
            width: 100%;
            height: 100%;
            display: grid;
            place-items: center;
            font-size: 2.2rem;
            font-weight: 800;
            color: var(--gold);
        }
        .code-badge {
            position: absolute;
            top: 10px;
            left: 10px;
            background: var(--dark);
            color: #fff;
            font-size: 0.7rem;
            font-weight: 800;
            padding: 4px 9px;
            border-radius: 999px;
            letter-spacing: 0.02em;
        }
        .heart-badge {
            position: absolute;
            top: 9px;
            right: 9px;
            width: 34px;
            height: 34px;
            border-radius: 50%;
            border: 1px solid #eadfce;
            background: rgba(255, 255, 255, 0.94);
            color: var(--gold-dark);
            display: grid;
            place-items: center;
            cursor: pointer;
            font-size: 1rem;
            line-height: 1;
            box-shadow: 0 2px 8px rgba(34, 25, 17, 0.1);
            transition: transform 0.14s ease, background 0.14s ease, color 0.14s ease;
        }
        .heart-badge:hover { transform: scale(1.06); }
        .heart-badge.active {
            background: #fff;
            color: #b91c1c;
            border-color: #f3c8c8;
        }

        .card-body {
            padding: 12px 13px 14px;
            display: flex;
            flex-direction: column;
            gap: 6px;
            flex: 1;
        }
        .card-cat {
            font-size: 0.67rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .card-title {
            margin: 0;
            font-size: 0.94rem;
            line-height: 1.28;
            font-weight: 700;
            color: var(--text);
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .sizes-row {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-start;
            gap: 5px;
            margin-top: 2px;
        }
        .sizes-pill {
            display: inline-block;
            background: var(--pill-bg);
            color: #514335;
            font-size: 0.71rem;
            font-weight: 600;
            padding: 4px 9px;
            border-radius: 10px;
            line-height: 1.3;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .card-bottom {
            margin-top: auto;
            padding-top: 8px;
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .stock-dot {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.72rem;
            font-weight: 700;
            white-space: nowrap;
        }
        .stock-dot::before {
            content: '';
            width: 7px;
            height: 7px;
            border-radius: 50%;
            display: inline-block;
            flex-shrink: 0;
        }
        .stock-dot.ok { color: var(--ok); }
        .stock-dot.ok::before { background: #16a34a; }
        .stock-dot.low { color: var(--low); }
        .stock-dot.low::before { background: #d97706; }
        .stock-dot.out { color: var(--out); }
        .stock-dot.out::before { background: #dc2626; }

        .card-price {
            font-size: 1.06rem;
            font-weight: 800;
            color: var(--gold);
            font-variant-numeric: tabular-nums;
            line-height: 1.18;
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            column-gap: 4px;
        }
        .price-tok { white-space: nowrap; }

        /* Single Action Button per Card */
        .card-action-wrap { padding-top: 5px; }
        .btn-card {
            width: 100%;
            min-height: 40px;
            border: 1.3px solid var(--gold);
            background: #fff;
            color: var(--dark);
            border-radius: 999px;
            padding: 10px 8px;
            font-size: 0.73rem;
            font-weight: 800;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            white-space: nowrap;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            transition: all 0.16s ease;
        }
        .btn-card:hover:not(:disabled) {
            background: var(--gold-soft);
            border-color: var(--gold-dark);
        }
        .btn-card.in-list {
            background: var(--dark);
            border-color: var(--dark);
            color: #fff;
        }
        .btn-card.in-list:hover {
            background: #3a2a1c;
        }
        .btn-card:disabled {
            opacity: 0.5;
            cursor: not-allowed;
            border-color: var(--border);
            color: var(--muted);
        }

        .empty { text-align: center; padding: 48px 16px; color: var(--muted); font-size: 0.95rem; }

        /* Size Picker Modal — Aleixa Large 2-Column Design */
        body.modal-open { overflow: hidden; }
        .modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 60;
            background: rgba(24, 18, 12, 0.62);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .modal-backdrop.open { display: flex; }
        .size-modal {
            position: relative;
            width: min(980px, 100%);
            max-height: calc(100dvh - 40px);
            background: #fff;
            border-radius: 26px;
            box-shadow: 0 32px 80px rgba(18, 12, 6, 0.38);
            display: grid;
            grid-template-columns: minmax(0, 1.35fr) minmax(330px, 1fr);
            overflow: hidden;
        }
        .modal-close {
            position: absolute;
            top: 18px;
            right: 18px;
            z-index: 10;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            border: 0;
            background: #2f251b;
            color: #fff;
            font-size: 1.35rem;
            line-height: 1;
            display: grid;
            place-items: center;
            cursor: pointer;
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.18);
            transition: transform 0.14s ease, background 0.14s ease;
        }
        .modal-close:hover { background: #140e09; transform: scale(1.05); }

        .size-modal-media {
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 36px 28px;
            min-height: 460px;
            overflow: hidden;
        }
        .size-modal-photo {
            width: 100%;
            height: 100%;
            max-height: 540px;
            object-fit: contain;
            display: block;
            border-radius: 14px;
        }
        .size-modal-placeholder {
            width: 100%;
            min-height: 280px;
            display: grid;
            place-items: center;
            background: #f8f4ed;
            border-radius: 18px;
            font-size: 4rem;
            font-weight: 800;
            color: var(--gold);
        }

        .size-modal-panel {
            background: #fcf9f3;
            border-left: 1px solid #f0e8db;
            padding: 36px 32px 30px;
            display: flex;
            flex-direction: column;
            gap: 18px;
            overflow-y: auto;
            max-height: calc(100dvh - 40px);
        }
        .size-modal-head { display: flex; flex-direction: column; gap: 6px; padding-right: 36px; }
        .size-modal-eyebrow {
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: #9b7a3f;
        }
        .size-modal-head h3 {
            margin: 0;
            font-size: clamp(1.32rem, 2.2vw, 1.72rem);
            line-height: 1.2;
            font-weight: 800;
            color: #1c1510;
            letter-spacing: -0.015em;
        }
        .size-modal-price {
            font-size: clamp(1.6rem, 2.6vw, 2rem);
            font-weight: 800;
            color: #c79c49;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
            line-height: 1.1;
            margin-top: 2px;
        }
        .size-label {
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: #8c6a2c;
            margin-bottom: 10px;
        }
        .size-grid { display: flex; flex-wrap: wrap; gap: 9px; }
        .size-opt {
            border: 1px solid #dfd3c0;
            background: #ffffff;
            color: #2b2118;
            padding: 9px 18px;
            min-height: 40px;
            border-radius: 999px;
            font-size: 0.85rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.14s ease;
        }
        .size-opt:hover:not(:disabled):not(.active) {
            border-color: var(--gold);
            background: #fffaf0;
        }
        .size-opt.active {
            background: var(--dark);
            border-color: var(--dark);
            color: #fff;
            box-shadow: 0 4px 12px rgba(35, 24, 15, 0.22);
        }
        .size-opt:disabled {
            opacity: 0.38;
            text-decoration: line-through;
            cursor: not-allowed;
        }

        .modal-specs {
            border-top: 1px solid #ece3d4;
            display: flex;
            flex-direction: column;
        }
        .modal-spec-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 10px 0;
            border-bottom: 1px solid #ece3d4;
            font-size: 0.88rem;
        }
        .modal-spec-row .spec-k { color: #7a6b5c; font-weight: 500; }
        .modal-spec-row .spec-v { color: #1f1711; font-weight: 700; text-align: right; }

        .btn-modal-add {
            width: 100%;
            min-height: 52px;
            border: 0;
            background: linear-gradient(90deg, #9f7529 0%, #c8a24e 48%, #ebd59c 100%);
            color: #23180f;
            border-radius: 999px;
            padding: 14px 22px;
            font-size: 0.88rem;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            cursor: pointer;
            box-shadow: 0 10px 24px rgba(159, 117, 41, 0.26);
            transition: transform 0.14s ease, filter 0.14s ease;
            margin-top: auto;
        }
        .btn-modal-add:hover:not(:disabled) { filter: brightness(1.03); transform: translateY(-1px); }
        .btn-modal-add:disabled {
            opacity: 0.45;
            cursor: not-allowed;
            background: #ddd3c3;
            color: #6b5e50;
            box-shadow: none;
        }
        .modal-in-cart-hint {
            font-size: 0.78rem;
            font-weight: 700;
            color: #15803d;
            text-align: center;
            margin: -6px 0 0;
        }

        /* Mobile Bottom-Sheet Modal & Responsive Polish */
        @media (max-width: 780px) {
            .modal-backdrop {
                align-items: flex-end;
                padding: 0;
            }
            .size-modal {
                width: 100%;
                max-height: 92dvh;
                border-radius: 24px 24px 0 0;
                grid-template-columns: minmax(0, 1fr);
                overflow-y: auto;
                -webkit-overflow-scrolling: touch;
            }
            .modal-close {
                position: absolute;
                top: 12px;
                right: 12px;
                width: 40px;
                height: 40px;
            }
            .size-modal-media {
                min-height: 210px;
                max-height: 36dvh;
                padding: 20px 24px 14px;
            }
            .size-modal-photo { max-height: 30dvh; }
            .size-modal-placeholder { min-height: 170px; font-size: 2.8rem; }
            .size-modal-panel {
                border-left: 0;
                border-top: 1px solid #f0e8db;
                padding: 18px 18px calc(22px + env(safe-area-inset-bottom));
                max-height: none;
                overflow-y: visible;
                gap: 14px;
            }
            .size-modal-head { padding-right: 0; }
            .size-modal-price { font-size: 1.55rem; }
            .size-opt { min-height: 44px; padding: 10px 18px; font-size: 0.9rem; }
            .modal-spec-row { padding: 8px 0; font-size: 0.85rem; }
            .btn-modal-add { min-height: 52px; font-size: 0.9rem; }
        }
        @media (max-width: 520px) {
            body { padding-bottom: calc(96px + env(safe-area-inset-bottom)); }
            .topbar { padding: 10px 12px; }
            .brand img, .brand-mark { width: 36px; height: 36px; }
            .brand h1 { font-size: 0.96rem; }
            .btn-cart-top { min-height: 40px; padding: 8px 12px; font-size: 0.8rem; }
            .wrap { padding: 12px 10px 26px; }
            .search-row input[type="search"] { font-size: 16px; padding: 11px 12px; }
            .toggle-stock { width: 100%; justify-content: center; padding: 10px 14px; }
            .chip { padding: 8px 14px; font-size: 0.82rem; }
            .grid { gap: 10px; }
            .card { border-radius: 15px; }
            .card-body { padding: 10px 10px 12px; gap: 5px; }
            .card-title { font-size: 0.87rem; min-height: 2.52em; }
            .sizes-pill { font-size: 0.68rem; padding: 3px 8px; }
            .card-price { font-size: 0.98rem; }
            .btn-card { min-height: 40px; padding: 9px 6px; font-size: 0.66rem; letter-spacing: 0.015em; gap: 4px; }
            .pastel-panel { padding: 15px; border-radius: 16px; }
            .field input, .field textarea { font-size: 16px; }
            .cart-bar {
                left: 10px;
                right: 10px;
                bottom: calc(10px + env(safe-area-inset-bottom));
                padding: 9px 10px 9px 16px;
            }
            .btn-bar-open { padding: 10px 14px; }
        }

        /* Dedicated Cart / "Mi lista" View (Aleixa Style) */
        .list-view { display: none; }
        .list-view.open { display: block; }
        .catalog-view.hidden { display: none; }

        .list-layout {
            display: grid;
            grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr);
            gap: 20px;
            align-items: start;
        }
        @media (max-width: 860px) {
            .list-layout { grid-template-columns: minmax(0, 1fr); }
        }
        .pastel-panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 20px;
            box-shadow: 0 4px 18px rgba(72, 52, 26, 0.05);
        }
        .panel-head-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 14px;
            padding-bottom: 12px;
            border-bottom: 1px solid #f2eadf;
        }
        .panel-head-row h2 { margin: 0; font-size: 1.2rem; }
        .panel-head-links { display: flex; flex-wrap: wrap; gap: 12px; }
        .link-btn {
            border: 0;
            background: transparent;
            color: var(--gold-dark);
            font-size: 0.74rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            cursor: pointer;
            padding: 4px 0;
        }
        .link-btn.danger { color: var(--muted); }
        .link-btn:hover { text-decoration: underline; }

        .cart-items-list { display: flex; flex-direction: column; gap: 14px; }
        .cart-item-row {
            display: grid;
            grid-template-columns: 76px minmax(0, 1fr) auto;
            gap: 14px;
            align-items: center;
            padding: 12px;
            border-radius: 16px;
            border: 1px solid #f2eadf;
            background: #fffdf9;
        }
        .cart-item-img {
            width: 76px;
            height: 88px;
            border-radius: 12px;
            object-fit: cover;
            background: #f5efe6;
        }
        .cart-item-info { min-width: 0; display: flex; flex-direction: column; gap: 5px; }
        .cart-item-meta {
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--muted);
        }
        .cart-item-title { font-size: 0.96rem; font-weight: 700; color: var(--text); }
        .cart-item-pills { display: flex; flex-wrap: wrap; gap: 6px; }
        .cart-pill {
            background: var(--pill-bg);
            color: #4f4133;
            font-size: 0.72rem;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 999px;
            white-space: nowrap;
        }
        .cart-item-right {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 8px;
        }
        .cart-item-subtotal {
            font-size: 1rem;
            font-weight: 800;
            color: var(--gold);
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .qty-stepper {
            display: inline-flex;
            align-items: center;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: #fff;
            overflow: hidden;
        }
        .qty-btn {
            border: 0;
            background: transparent;
            color: var(--text);
            width: 30px;
            height: 30px;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
        }
        .qty-val { min-width: 24px; text-align: center; font-size: 0.86rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .btn-remove {
            border: 0;
            background: transparent;
            color: var(--muted);
            font-size: 0.76rem;
            font-weight: 600;
            cursor: pointer;
            padding: 0;
        }
        .btn-remove:hover { color: var(--out); }
        @media (max-width: 540px) {
            .cart-item-row { grid-template-columns: 68px minmax(0, 1fr); }
            .cart-item-right {
                grid-column: 1 / -1;
                flex-direction: row;
                justify-content: space-between;
                align-items: center;
                padding-top: 8px;
                border-top: 1px solid #f2eadf;
            }
        }

        .right-stack { display: flex; flex-direction: column; gap: 16px; }
        .summary-line {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            font-size: 0.9rem;
            padding: 6px 0;
            color: #4f4133;
        }
        .summary-total {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding-top: 12px;
            margin-top: 8px;
            border-top: 1px solid var(--border);
        }
        .summary-total span { font-size: 0.98rem; font-weight: 700; }
        .summary-total strong {
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--gold);
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .summary-note { font-size: 0.78rem; color: var(--muted); margin: 10px 0 0; }

        .form-stack { display: flex; flex-direction: column; gap: 12px; }
        .form-head h3 { margin: 0; font-size: 1.15rem; }
        .form-head p { margin: 4px 0 0; font-size: 0.84rem; color: var(--muted); }
        .field { display: flex; flex-direction: column; gap: 5px; }
        .field label {
            font-size: 0.7rem;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--muted);
        }
        .field input, .field textarea {
            width: 100%;
            padding: 11px 13px;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: #fff;
            font-size: 0.92rem;
            color: var(--text);
            font-family: inherit;
        }
        .field textarea { min-height: 76px; resize: vertical; }
        .btn-wa-send {
            width: 100%;
            border: 0;
            border-radius: 999px;
            background: var(--green);
            color: #fff;
            padding: 14px 18px;
            font-size: 0.88rem;
            font-weight: 800;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 8px 20px rgba(34, 197, 94, 0.28);
        }
        .btn-wa-send:hover { background: var(--green-dark); }

        /* Bottom floating bar when browsing catalog */
        .cart-bar {
            position: fixed;
            left: 12px;
            right: 12px;
            bottom: 12px;
            z-index: 35;
            max-width: 720px;
            margin: 0 auto;
            background: var(--dark);
            color: #fff;
            border-radius: 999px;
            padding: 10px 12px 10px 18px;
            box-shadow: 0 12px 30px rgba(34, 25, 17, 0.28);
            display: none;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .cart-bar.open { display: flex; }
        .cart-bar-info { min-width: 0; display: flex; flex-direction: column; }
        .cart-bar-info strong { font-size: 0.88rem; white-space: nowrap; }
        .cart-bar-info small { font-size: 0.76rem; color: #e2d5c1; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .btn-bar-open {
            border: 0;
            border-radius: 999px;
            background: var(--gold);
            color: #fff;
            padding: 10px 16px;
            font-size: 0.8rem;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
        }

        /* Toast */
        .toast {
            position: fixed;
            bottom: 78px;
            left: 50%;
            transform: translateX(-50%) translateY(10px);
            background: var(--dark);
            color: #fff;
            padding: 10px 16px;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 700;
            opacity: 0;
            pointer-events: none;
            z-index: 70;
            transition: all 0.2s ease;
            white-space: nowrap;
        }
        .toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
    </style>
</head>
<body>
<header class="topbar">
    <div class="topbar-inner">
        <a class="brand" id="brandHome" href="javascript:void(0)">
            @if($logoUri)
                <img src="{{ $logoUri }}" alt="{{ $store->name }}">
            @else
                <div class="brand-mark">{{ mb_strtoupper(mb_substr($store->name, 0, 1)) }}</div>
            @endif
            <div class="brand-text">
                <h1>{{ $store->name }}</h1>
                <small>Catálogo en vivo · agrega tus favoritas a tu lista</small>
            </div>
        </a>
        <div class="header-actions">
            @if($waDigits)
                <a class="wa-pill" href="https://wa.me/{{ $waDigits }}" target="_blank" rel="noopener">WhatsApp</a>
            @endif
            <button type="button" id="topCartBtn" class="btn-cart-top" aria-label="Ver mi lista o carrito">
                <span>🛍️ Mi lista</span>
                <span id="topCartBadge" class="cart-count-pill">0</span>
            </button>
        </div>
    </div>
</header>

<main class="wrap">
    <!-- ==================== CATALOG VIEW ==================== -->
    <div id="catalogView" class="catalog-view">
        @if(!empty($depositPolicy['require_deposit_for_new']))
            @php
                $depLabel = ($depositPolicy['deposit_mode'] ?? 'fixed') === 'percent'
                    ? rtrim(rtrim(number_format((float) ($depositPolicy['deposit_value'] ?? 0), 2, '.', ''), '0'), '.') . '% del total'
                    : $currencyPrefix . ' ' . number_format((float) ($depositPolicy['deposit_value'] ?? 0), 2, '.', ',');
            @endphp
            <div class="deposit-banner" role="note">
                <strong>¿Cómo funciona el apartado?</strong> Clientas nuevas confirman su apartado con un depósito de <strong style="white-space:nowrap;">{{ $depLabel }}</strong>. Los artículos siguen disponibles hasta confirmar el pago. Clientas habituales pueden apartar directo.
            </div>
        @endif

        <section class="controls">
            <div class="search-row">
                <input id="q" type="search" placeholder="Buscar prenda o código (ej. K-222)..." autocomplete="off">
                <label class="toggle-stock">
                    <input id="onlyStock" type="checkbox" checked> Solo disponibles
                </label>
            </div>
            <div id="catChips" class="chips">
                <button type="button" class="chip active" data-cat="">Todas</button>
                @foreach($categories as $cat)
                    <button type="button" class="chip" data-cat="{{ $cat }}">{{ $cat }}</button>
                @endforeach
            </div>
        </section>

        <section id="grid" class="grid" aria-label="Productos disponibles"></section>
        <p id="empty" class="empty" style="display:none;">No hay productos disponibles con ese filtro.</p>
    </div>

    <!-- ==================== CART / "MI LISTA" VIEW ==================== -->
    <section id="listView" class="list-view" aria-label="Mi lista de artículos">
        <div class="list-layout">
            <div class="pastel-panel">
                <div class="panel-head-row">
                    <h2>Tus artículos <span id="listTitleCount" style="color:var(--muted);font-size:0.95rem;">(0)</span></h2>
                    <div class="panel-head-links">
                        <button type="button" id="backToCatalogBtn" class="link-btn">+ Seguir viendo</button>
                        <button type="button" id="clearCartBtn" class="link-btn danger">Vaciar lista</button>
                    </div>
                </div>
                <div id="cartItemsContainer" class="cart-items-list"></div>
                <div id="cartEmptyState" class="empty" style="display:none;padding:30px 10px;">
                    <p style="margin:0 0 12px;">Tu lista está vacía por ahora.</p>
                    <button type="button" id="emptyBackBtn" class="btn-modal-add" style="width:auto;padding:11px 22px;">Explorar catálogo</button>
                </div>
            </div>

            <div class="right-stack">
                <div class="pastel-panel">
                    <div class="summary-line"><span>Artículos</span><strong id="sumArticles">0</strong></div>
                    <div class="summary-line"><span>Piezas en total</span><strong id="sumPieces">0</strong></div>
                    <div class="summary-total">
                        <span>Total estimado</span>
                        <strong id="sumTotal">{{ $currencyPrefix }} 0.00</strong>
                    </div>
                    <p class="summary-note">El envío y la disponibilidad final se confirman por WhatsApp.</p>
                </div>

                <div class="pastel-panel">
                    <form id="sendListForm" class="form-stack">
                        <div class="form-head">
                            <h3>Envíanos tu lista</h3>
                            <p>Completa tus datos y te contactamos para confirmar disponibilidad, envío y forma de pago.</p>
                        </div>
                        <div class="field">
                            <label for="custName">Nombre completo</label>
                            <input id="custName" type="text" placeholder="Tu nombre" maxlength="120">
                        </div>
                        <div class="field">
                            <label for="custPhone">WhatsApp</label>
                            <input id="custPhone" type="tel" placeholder="(978) 000-0000" maxlength="40">
                        </div>
                        <div class="field">
                            <label for="custNote">Notas para {{ $store->name }}</label>
                            <textarea id="custNote" placeholder="Ej.: Necesito el pedido antes del viernes o alguna consulta de talla."></textarea>
                        </div>
                        <button type="submit" id="sendWaBtn" class="btn-wa-send">
                            <span>Enviar mi lista por WhatsApp</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </section>
</main>

<!-- Floating Compact Cart Bar (only while browsing catalog) -->
<div id="cartBar" class="cart-bar" role="region" aria-label="Resumen de mi lista">
    <div class="cart-bar-info">
        <strong id="cartBarCount">0 prendas en tu lista</strong>
        <small id="cartBarTotal">{{ $currencyPrefix }} 0.00</small>
    </div>
    <button type="button" id="openCartBarBtn" class="btn-bar-open">Ver mi lista →</button>
</div>

<!-- Size / Variant Selection Modal — Aleixa Style -->
<div id="sizeModalBackdrop" class="modal-backdrop" role="dialog" aria-modal="true" aria-label="Elegir talla">
    <div class="size-modal">
        <button type="button" id="closeSizeModal" class="modal-close" aria-label="Cerrar">×</button>
        <div class="size-modal-media">
            <img id="modalThumb" class="size-modal-photo" src="" alt="" style="display:none;">
            <div id="modalPlaceholder" class="size-modal-placeholder" style="display:none;"></div>
        </div>
        <div class="size-modal-panel">
            <div class="size-modal-head">
                <span id="modalCode" class="size-modal-eyebrow"></span>
                <h3 id="modalTitle"></h3>
                <div id="modalPrice" class="size-modal-price"></div>
            </div>
            <div>
                <div class="size-label">Elige tu talla</div>
                <div id="modalSizesGrid" class="size-grid"></div>
            </div>
            <div id="modalSpecs" class="modal-specs"></div>
            <p id="modalInCartHint" class="modal-in-cart-hint" style="display:none;"></p>
            <button type="button" id="modalAddBtn" class="btn-modal-add">Agregar a mi lista</button>
        </div>
    </div>
</div>

<div id="toast" class="toast" role="status" aria-live="polite"></div>

<script>
const ITEMS = @json($items);
const STORE_ID = @json($store->id);
const STORE_NAME = @json($store->name);
const WA_DIGITS = @json($waDigits);
const CURRENCY = @json($currencyPrefix);
const STORAGE_KEY = `keylashop_catalog_cart_${STORE_ID}`;

let activeCat = '';
let cart = []; // [{ key, productId, variantId, code, category, name, label, priceNum, img, qty }]
let modalProductId = null;
let modalVariantId = null;
let toastTimer = null;

try {
    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
    if (Array.isArray(saved)) cart = saved.filter(x => x && x.key && x.qty > 0);
} catch { cart = []; }

function saveCart() {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(cart)); } catch {}
}

function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function formatMoney(num) {
    const n = Number(num || 0);
    return `${CURRENCY} ${n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function showToast(msg) {
    const el = document.getElementById('toast');
    el.textContent = msg;
    el.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove('show'), 2200);
}

function totalPieces() {
    return cart.reduce((acc, c) => acc + Number(c.qty || 1), 0);
}

function totalAmount() {
    return cart.reduce((acc, c) => acc + (Number(c.priceNum || 0) * Number(c.qty || 1)), 0);
}

function priceRangeLabel(item) {
    const min = Number(item.price_num || 0);
    const max = Number(item.max_price_num || min);
    if (max > min + 0.001) {
        return `${formatMoney(min)} – ${formatMoney(max)}`;
    }
    return formatMoney(min);
}

function priceRangeHtml(item) {
    const min = Number(item.price_num || 0);
    const max = Number(item.max_price_num || min);
    if (max > min + 0.001) {
        return `<span class="price-tok">${escapeHtml(formatMoney(min))}</span><span class="price-tok">– ${escapeHtml(formatMoney(max))}</span>`;
    }
    return `<span class="price-tok">${escapeHtml(formatMoney(min))}</span>`;
}

function compactSizesText(it) {
    if (!it.variants || it.variants.length <= 1) return 'Talla: Única';
    const rawLabels = it.variants.map(v => String(v.label || v.sku || '').trim()).filter(Boolean);
    if (!rawLabels.length) return 'Varias tallas';
    // If all variants share a "Color / Size" prefix (e.g. "Negro / M", "Negro / L"), compact to "Tallas: M · L · XL"
    const split = rawLabels.map(l => l.split('/').map(s => s.trim()).filter(Boolean));
    if (split.every(parts => parts.length === 2)) {
        const firstSet = new Set(split.map(parts => parts[0].toLowerCase()));
        if (firstSet.size === 1) {
            return `Tallas: ${split.map(parts => parts[1]).join(' · ')}`;
        }
    }
    return `Tallas: ${rawLabels.join(' · ')}`;
}

function updateCartChrome() {
    const pieces = totalPieces();
    const sum = totalAmount();
    const topBtn = document.getElementById('topCartBtn');
    const topBadge = document.getElementById('topCartBadge');
    topBadge.textContent = String(pieces);
    topBtn.classList.toggle('has-items', pieces > 0);

    const bar = document.getElementById('cartBar');
    const listOpen = document.getElementById('listView').classList.contains('open');
    bar.classList.toggle('open', pieces > 0 && !listOpen);
    document.getElementById('cartBarCount').textContent = `${pieces} ${pieces === 1 ? 'artículo en tu lista' : 'artículos en tu lista'}`;
    document.getElementById('cartBarTotal').textContent = `Total estimado: ${formatMoney(sum)}`;
}

function addVariantToCart(item, variant) {
    const v = variant || item.variants[0];
    if (!item || !v || !v.in_stock) return;
    const key = `${item.id}:${v.id}`;
    const existing = cart.find(c => c.key === key);
    const img = item.images.find(im => im.variant_id === v.id) || item.images[0];
    if (existing) {
        existing.qty = Math.min(20, existing.qty + 1);
    } else {
        cart.push({
            key,
            productId: item.id,
            variantId: v.id,
            code: item.code,
            category: item.category || '',
            name: item.name,
            label: v.label || 'Única',
            priceNum: Number(v.price_num || item.price_num || 0),
            img: img ? img.url : '',
            qty: 1,
        });
    }
    saveCart();
    updateCartChrome();
    renderGrid();
    renderCartView();
    showToast(`✓ Agregado: ${item.name}${v.label && item.variants.length > 1 ? ' (' + v.label + ')' : ''}`);
}

function toggleSingleItem(itemId) {
    const item = ITEMS.find(x => x.id === itemId);
    if (!item || !item.in_stock) return;
    const v = item.variants[0];
    const key = `${item.id}:${v.id}`;
    const idx = cart.findIndex(c => c.key === key);
    if (idx >= 0) {
        openCartView();
        return;
    }
    addVariantToCart(item, v);
}

function openSizeModal(itemId) {
    const item = ITEMS.find(x => x.id === itemId);
    if (!item || !item.in_stock) return;
    modalProductId = item.id;
    const firstInStock = item.variants.find(v => v.in_stock) || item.variants[0];
    modalVariantId = firstInStock ? firstInStock.id : null;
    renderSizeModal();
    document.getElementById('sizeModalBackdrop').classList.add('open');
    document.body.classList.add('modal-open');
}

function closeSizeModal() {
    document.getElementById('sizeModalBackdrop').classList.remove('open');
    document.body.classList.remove('modal-open');
    modalProductId = null;
    modalVariantId = null;
}

function pickModalVariant(variantId) {
    modalVariantId = variantId;
    renderSizeModal();
}

function renderSizeModal() {
    const item = ITEMS.find(x => x.id === modalProductId);
    if (!item) return;
    const chosen = item.variants.find(v => v.id === modalVariantId) || item.variants[0];
    const img = item.images.find(im => chosen && im.variant_id === chosen.id) || item.images[0];
    const thumbEl = document.getElementById('modalThumb');
    const phEl = document.getElementById('modalPlaceholder');
    if (img) {
        const fastSrc = img.url;
        const hiResSrc = img.large_url || img.url;
        thumbEl.src = fastSrc;
        thumbEl.alt = item.name;
        thumbEl.style.display = 'block';
        phEl.style.display = 'none';
        if (hiResSrc && hiResSrc !== fastSrc) {
            const targetProductId = item.id;
            const targetVariantId = chosen ? chosen.id : null;
            const pre = new Image();
            pre.onload = () => {
                if (modalProductId === targetProductId && modalVariantId === targetVariantId) {
                    thumbEl.src = hiResSrc;
                }
            };
            pre.src = hiResSrc;
        }
    } else {
        thumbEl.style.display = 'none';
        phEl.textContent = (item.name || 'K').slice(0, 1).toUpperCase();
        phEl.style.display = 'grid';
    }

    document.getElementById('modalCode').textContent = `${item.category || 'CATÁLOGO'} · #${item.code}`;
    document.getElementById('modalTitle').textContent = item.name;
    document.getElementById('modalPrice').textContent = chosen ? formatMoney(chosen.price_num) : priceRangeLabel(item);

    document.getElementById('modalSizesGrid').innerHTML = item.variants.map(v => `
        <button type="button" class="size-opt ${chosen && v.id === chosen.id ? 'active' : ''}" ${v.in_stock ? '' : 'disabled'} onclick="pickModalVariant(${v.id})">
            ${escapeHtml(v.label || v.sku)}
        </button>
    `).join('');

    const specs = [];
    specs.push({ k: 'Artículo', v: `#${item.code}` });
    if (chosen && chosen.attrs && typeof chosen.attrs === 'object') {
        Object.entries(chosen.attrs).forEach(([attrK, attrV]) => {
            if (attrK && attrV) specs.push({ k: attrK, v: attrV });
        });
    } else if (chosen && chosen.label) {
        specs.push({ k: 'Talla', v: chosen.label });
    }
    let stateHtml = '<span class="stock-dot out">Agotado</span>';
    if (chosen && chosen.in_stock) {
        if (chosen.available !== null && chosen.available <= 3) {
            stateHtml = `<span class="stock-dot low">Últimas ${chosen.available}</span>`;
        } else {
            stateHtml = '<span class="stock-dot ok">Disponible</span>';
        }
    }
    document.getElementById('modalSpecs').innerHTML = specs.map(s => `
        <div class="modal-spec-row">
            <span class="spec-k">${escapeHtml(s.k)}</span>
            <span class="spec-v">${escapeHtml(s.v)}</span>
        </div>
    `).join('') + `
        <div class="modal-spec-row">
            <span class="spec-k">Estado</span>
            <span class="spec-v">${stateHtml}</span>
        </div>
    `;

    const existing = chosen ? cart.find(c => c.key === `${item.id}:${chosen.id}`) : null;
    const hintEl = document.getElementById('modalInCartHint');
    const addBtn = document.getElementById('modalAddBtn');
    if (existing) {
        hintEl.textContent = `✓ Ya tienes ${existing.qty} en tu lista`;
        hintEl.style.display = 'block';
        addBtn.textContent = 'Agregar otra a mi lista';
    } else {
        hintEl.style.display = 'none';
        addBtn.textContent = 'Agregar a mi lista';
    }
    addBtn.disabled = !chosen || !chosen.in_stock;
}

function confirmModalAdd() {
    const item = ITEMS.find(x => x.id === modalProductId);
    if (!item) return;
    const chosen = item.variants.find(v => v.id === modalVariantId);
    if (!chosen || !chosen.in_stock) return;
    addVariantToCart(item, chosen);
    closeSizeModal();
}

function changeQty(key, delta) {
    const idx = cart.findIndex(c => c.key === key);
    if (idx < 0) return;
    const next = cart[idx].qty + delta;
    if (next <= 0) cart.splice(idx, 1);
    else cart[idx].qty = Math.min(20, next);
    saveCart();
    updateCartChrome();
    renderCartView();
    renderGrid();
}

function removeFromCart(key) {
    cart = cart.filter(c => c.key !== key);
    saveCart();
    updateCartChrome();
    renderCartView();
    renderGrid();
}

function clearCart() {
    cart = [];
    saveCart();
    updateCartChrome();
    renderCartView();
    renderGrid();
}

function openCartView() {
    document.getElementById('catalogView').classList.add('hidden');
    document.getElementById('listView').classList.add('open');
    renderCartView();
    updateCartChrome();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function closeCartView() {
    document.getElementById('listView').classList.remove('open');
    document.getElementById('catalogView').classList.remove('hidden');
    updateCartChrome();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function renderCartView() {
    const container = document.getElementById('cartItemsContainer');
    const emptyState = document.getElementById('cartEmptyState');
    const pieces = totalPieces();
    const sum = totalAmount();

    document.getElementById('listTitleCount').textContent = `(${cart.length})`;
    document.getElementById('sumArticles').textContent = String(cart.length);
    document.getElementById('sumPieces').textContent = String(pieces);
    document.getElementById('sumTotal').textContent = formatMoney(sum);

    if (!cart.length) {
        container.innerHTML = '';
        emptyState.style.display = 'block';
        return;
    }
    emptyState.style.display = 'none';

    container.innerHTML = cart.map(c => {
        const lineSub = Number(c.priceNum || 0) * Number(c.qty || 1);
        const encodedKey = escapeHtml(c.key);
        return `
        <div class="cart-item-row">
            ${c.img ? `<img class="cart-item-img" src="${escapeHtml(c.img)}" alt="${escapeHtml(c.name)}">` : `<div class="cart-item-img" style="display:grid;place-items:center;color:var(--gold);font-weight:800;font-size:1.3rem;">${escapeHtml(c.name.slice(0,1).toUpperCase())}</div>`}
            <div class="cart-item-info">
                <div class="cart-item-meta">${escapeHtml(c.category || 'CATÁLOGO')} · ${escapeHtml(c.code)}</div>
                <div class="cart-item-title">${escapeHtml(c.name)}</div>
                <div class="cart-item-pills">
                    <span class="cart-pill">Talla: ${escapeHtml(c.label || 'Única')}</span>
                    <span class="cart-pill">${escapeHtml(formatMoney(c.priceNum))} c/u</span>
                </div>
            </div>
            <div class="cart-item-right">
                <strong class="cart-item-subtotal">${escapeHtml(formatMoney(lineSub))}</strong>
                <div class="qty-stepper">
                    <button type="button" class="qty-btn" onclick="changeQty('${encodedKey}', -1)" aria-label="Quitar 1">−</button>
                    <span class="qty-val">${c.qty}</span>
                    <button type="button" class="qty-btn" onclick="changeQty('${encodedKey}', 1)" aria-label="Agregar 1">+</button>
                </div>
                <button type="button" class="btn-remove" onclick="removeFromCart('${encodedKey}')">🗑 Quitar</button>
            </div>
        </div>`;
    }).join('');
}

function sendListToWhatsApp(e) {
    e.preventDefault();
    if (!cart.length) {
        showToast('Agrega al menos un artículo a tu lista');
        return;
    }
    if (!WA_DIGITS) {
        showToast('WhatsApp no está configurado en esta tienda');
        return;
    }
    const name = (document.getElementById('custName').value || '').trim();
    const phone = (document.getElementById('custPhone').value || '').trim();
    const note = (document.getElementById('custNote').value || '').trim();

    const lines = [`Hola ${STORE_NAME}, te envío mi lista de artículos:`];
    lines.push('');
    cart.forEach(c => {
        const sizeTxt = c.label && c.label !== 'Única' ? ` · Talla ${c.label}` : '';
        const qtyTxt = c.qty > 1 ? ` ×${c.qty}` : '';
        lines.push(`• ${c.code} ${c.name}${sizeTxt}${qtyTxt} (${formatMoney(c.priceNum * c.qty)})`);
    });
    lines.push('');
    lines.push(`Total estimado: ${formatMoney(totalAmount())}`);
    if (name) lines.push(`Nombre: ${name}`);
    if (phone) lines.push(`WhatsApp: ${phone}`);
    if (note) lines.push(`Nota: ${note}`);

    const url = `https://wa.me/${WA_DIGITS}?text=${encodeURIComponent(lines.join('\n'))}`;
    window.open(url, '_blank', 'noopener');
}

function renderGrid() {
    const q = (document.getElementById('q').value || '').trim().toLowerCase();
    const onlyStock = document.getElementById('onlyStock').checked;
    const filtered = ITEMS.filter(it => {
        if (onlyStock && !it.in_stock) return false;
        if (activeCat && it.category !== activeCat) return false;
        if (q && !it.name.toLowerCase().includes(q) && !it.code.toLowerCase().includes(q)) return false;
        return true;
    });

    const grid = document.getElementById('grid');
    const empty = document.getElementById('empty');
    if (!filtered.length) {
        grid.innerHTML = '';
        empty.style.display = 'block';
        return;
    }
    empty.style.display = 'none';

    grid.innerHTML = filtered.map(it => {
        const img = it.images[0];
        const hasMultiple = it.variants.length > 1;
        const inCartAny = cart.some(c => c.productId === it.id);

        let stockHtml = '';
        if (!it.in_stock) stockHtml = '<span class="stock-dot out">Agotado</span>';
        else if (it.available !== null && it.available <= 3) stockHtml = `<span class="stock-dot low">Últimas ${it.available}</span>`;
        else stockHtml = '<span class="stock-dot ok">Disponible</span>';

        const sizesText = compactSizesText(it);

        const photoClick = it.in_stock
            ? (hasMultiple ? `openSizeModal(${it.id})` : `toggleSingleItem(${it.id})`)
            : '';

        let buttonHtml = '';
        if (!it.in_stock) {
            buttonHtml = `<button type="button" class="btn-card" disabled>Agotado</button>`;
        } else if (hasMultiple) {
            buttonHtml = `<button type="button" class="btn-card ${inCartAny ? 'in-list' : ''}" onclick="openSizeModal(${it.id})">${inCartAny ? '♥ Elegir otra' : '♡ Elegir talla'}</button>`;
        } else {
            buttonHtml = `<button type="button" class="btn-card ${inCartAny ? 'in-list' : ''}" onclick="toggleSingleItem(${it.id})">${inCartAny ? '♥ En mi lista' : '♡ Agregar a mi lista'}</button>`;
        }

        return `<article class="card ${it.in_stock ? '' : 'soldout'}">
            <div class="photo-box" ${photoClick ? `onclick="${photoClick}"` : ''}>
                ${img ? `<img src="${escapeHtml(img.url)}" alt="${escapeHtml(it.name)}" loading="lazy">` : `<div class="photo-placeholder">${escapeHtml(it.name.slice(0,1).toUpperCase())}</div>`}
                <span class="code-badge">${escapeHtml(it.code)}</span>
                ${it.in_stock ? `<button type="button" class="heart-badge ${inCartAny ? 'active' : ''}" aria-label="${hasMultiple ? 'Elegir talla' : 'Agregar a mi lista'}" onclick="event.stopPropagation(); ${photoClick}">${inCartAny ? '♥' : '♡'}</button>` : ''}
            </div>
            <div class="card-body">
                <div class="card-cat">${escapeHtml(it.category || 'CATÁLOGO')}</div>
                <h2 class="card-title">${escapeHtml(it.name)}</h2>
                <div class="sizes-row">
                    <span class="sizes-pill" title="${escapeHtml(sizesText)}">${escapeHtml(sizesText)}</span>
                </div>
                <div class="card-bottom">
                    ${stockHtml}
                    <div class="card-price">${priceRangeHtml(it)}</div>
                    <div class="card-action-wrap">${buttonHtml}</div>
                </div>
            </div>
        </article>`;
    }).join('');
}

document.getElementById('q').addEventListener('input', renderGrid);
document.getElementById('onlyStock').addEventListener('change', renderGrid);
document.getElementById('catChips').addEventListener('click', e => {
    const btn = e.target.closest('.chip');
    if (!btn) return;
    document.querySelectorAll('#catChips .chip').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    activeCat = btn.dataset.cat || '';
    renderGrid();
});
document.getElementById('topCartBtn').addEventListener('click', () => {
    if (document.getElementById('listView').classList.contains('open')) closeCartView();
    else openCartView();
});
document.getElementById('openCartBarBtn').addEventListener('click', openCartView);
document.getElementById('brandHome').addEventListener('click', closeCartView);
document.getElementById('backToCatalogBtn').addEventListener('click', closeCartView);
document.getElementById('emptyBackBtn').addEventListener('click', closeCartView);
document.getElementById('clearCartBtn').addEventListener('click', clearCart);
document.getElementById('sendListForm').addEventListener('submit', sendListToWhatsApp);
document.getElementById('closeSizeModal').addEventListener('click', closeSizeModal);
document.getElementById('modalAddBtn').addEventListener('click', confirmModalAdd);
document.getElementById('sizeModalBackdrop').addEventListener('click', e => {
    if (e.target.id === 'sizeModalBackdrop') closeSizeModal();
});
document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && document.getElementById('sizeModalBackdrop').classList.contains('open')) {
        closeSizeModal();
    }
});

updateCartChrome();
renderGrid();
</script>
</body>
</html>
