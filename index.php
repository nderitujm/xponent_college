
<?php
require_once __DIR__ . '/config/database.php';

// Load active courses
$stmt = $pdo->query(
    "SELECT id, course_name, course_category,
            course_description, duration, image_path
     FROM courses
     WHERE course_status = 'active'
     ORDER BY id ASC"
);

$courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Secure output function
function e($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Project base URL
$baseUrl = '/xponent_college/';
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Xponent Technical Training College</title>

    <meta name="description"
          content="Xponent Technical Training College offers practical technical, professional and career-focused training programmes.">

    <meta name="theme-color" content="#10243a">

    <link rel="stylesheet" href="<?= e($baseUrl) ?>assets/css/style.css">

    <style>
        :root {
            --xg-navy: #10243a;
            --xg-navy-light: #1b3b5c;
            --xg-gold: #c99a24;
            --xg-gold-light: #e1b94f;
            --xg-light: #f5f7fa;
            --xg-text: #586575;
        }

        html {
            scroll-behavior: smooth;
            scroll-padding-top: 110px;
        }

        body {
            overflow-x: hidden;
        }

        /* HEADER AND NAVIGATION */

        .site-header {
            background: #ffffff;
            border-bottom: 3px solid var(--xg-gold);
            box-shadow: 0 3px 18px rgba(16,36,58,0.08);
            position: sticky;
            top: 0;
            z-index: 1000;
            width: 100%;
        }

        .site-header .nav-container {
            min-height: 110px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 25px;
            position: relative;
        }

        .site-header .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
            flex-shrink: 0;
            line-height: 1.2;
            min-width: 0;
        }

        .site-header .brand-logo {
            display: block;
            width: 76px;
            height: 76px;
            max-width: none;
            object-fit: contain;
            object-position: center;
            flex-shrink: 0;
        }

        .brand-text {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .brand-text strong {
            color: var(--xg-navy);
            font-size: 15px;
            font-weight: 800;
            line-height: 1.3;
        }

        .brand-text small {
            color: #98721c;
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1px;
        }

        .site-header .navigation {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 25px;
        }

        .site-header .navigation a {
            text-decoration: none;
            color: var(--xg-navy);
            font-size: 14px;
            font-weight: 700;
            position: relative;
            transition: color 0.3s ease;
        }

        .site-header .navigation a:not(.login-link)::after {
            content: "";
            position: absolute;
            left: 0;
            bottom: -7px;
            width: 0;
            height: 2px;
            background: var(--xg-gold);
            transition: width 0.3s ease;
        }

        .site-header .navigation a:not(.login-link):hover::after {
            width: 100%;
        }

        .site-header .navigation a:hover {
            color: var(--xg-gold) !important;
        }

        .site-header .navigation .login-link {
            background: var(--xg-navy);
            color: #ffffff !important;
            padding: 11px 20px;
            border-radius: 6px;
            transition: all 0.3s ease;
        }

        .site-header .navigation .login-link:hover {
            background: var(--xg-gold);
            color: var(--xg-navy) !important;
            transform: translateY(-2px);
        }

        /* MOBILE MENU BUTTON */

        .mobile-menu-toggle {
            display: none;
            width: 45px;
            height: 42px;
            padding: 9px;
            background: var(--xg-navy);
            border: 1px solid var(--xg-gold);
            border-radius: 6px;
            cursor: pointer;
            flex-shrink: 0;
        }

        .mobile-menu-toggle span {
            display: block;
            width: 23px;
            height: 2px;
            background: #ffffff;
            margin: 5px auto;
            border-radius: 3px;
            transition: all 0.3s ease;
        }

        .mobile-menu-toggle:hover {
            background: var(--xg-gold);
        }

        .mobile-menu-toggle:hover span {
            background: var(--xg-navy);
        }

        .mobile-menu-toggle.active span:nth-child(1) {
            transform: translateY(7px) rotate(45deg);
        }

        .mobile-menu-toggle.active span:nth-child(2) {
            opacity: 0;
        }

        .mobile-menu-toggle.active span:nth-child(3) {
            transform: translateY(-7px) rotate(-45deg);
        }

        /* HERO SECTION */

        .xg-hero {
            position: relative;
            overflow: hidden;
            background:
                radial-gradient(
                    circle at 85% 20%,
                    rgba(201,154,36,0.15),
                    transparent 30%
                ),
                linear-gradient(
                    120deg,
                    #0b1d30,
                    #10243a 55%,
                    #1b3b5c
                );
            padding: 95px 0 100px;
            color: #ffffff;
        }

        .xg-hero::before {
            content: "";
            position: absolute;
            width: 450px;
            height: 450px;
            border: 1px solid rgba(225,185,79,0.16);
            border-radius: 50%;
            right: -180px;
            top: -180px;
            pointer-events: none;
        }

        .xg-hero::after {
            content: "";
            position: absolute;
            width: 300px;
            height: 300px;
            border: 1px solid rgba(225,185,79,0.12);
            border-radius: 50%;
            right: 8%;
            bottom: -220px;
            pointer-events: none;
        }

        .xg-hero-container {
            position: relative;
            z-index: 2;
            display: grid;
            grid-template-columns: 1.05fr 0.95fr;
            gap: 65px;
            align-items: center;
        }

        .xg-hero-content {
            max-width: 650px;
        }

        .xg-hero-label {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--xg-gold-light);
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 22px;
        }

        .xg-hero-label::before {
            content: "";
            width: 30px;
            height: 2px;
            background: var(--xg-gold);
        }

        .xg-hero h1 {
            color: #ffffff;
            font-size: clamp(38px, 5vw, 62px);
            line-height: 1.13;
            font-weight: 800;
            margin: 0 0 25px;
            letter-spacing: -1.5px;
        }

        .xg-hero h1 span {
            color: var(--xg-gold-light);
        }

        .xg-hero-description {
            color: #d4dce6;
            font-size: 16px;
            line-height: 1.9;
            max-width: 560px;
            margin-bottom: 32px;
        }

        .xg-hero-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
        }

        .xg-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 15px 25px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 14px;
            font-weight: 700;
            transition: all 0.3s ease;
        }

        .xg-btn-primary {
            background: var(--xg-gold);
            color: var(--xg-navy);
            border: 2px solid var(--xg-gold);
        }

        .xg-btn-primary:hover {
            background: var(--xg-gold-light);
            border-color: var(--xg-gold-light);
            transform: translateY(-3px);
        }

        .xg-btn-outline {
            border: 2px solid rgba(255,255,255,0.65);
            color: #ffffff;
        }

        .xg-btn-outline:hover {
            background: #ffffff;
            color: var(--xg-navy);
            border-color: #ffffff;
            transform: translateY(-3px);
        }

        /* HERO VISUAL */

        .xg-hero-visual {
            position: relative;
            min-height: 390px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .xg-visual-main {
            width: 100%;
            max-width: 450px;
            background: rgba(255,255,255,0.08);
            border: 1px solid rgba(255,255,255,0.17);
            border-radius: 18px;
            padding: 30px;
            backdrop-filter: blur(12px);
            box-shadow: 0 25px 65px rgba(0,0,0,0.22);
        }

        .xg-visual-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 28px;
        }

        .xg-visual-logo {
            width: 48px;
            height: 48px;
            flex-shrink: 0;
            display: flex;
            justify-content: center;
            align-items: center;
            background: var(--xg-gold);
            color: var(--xg-navy);
            font-size: 25px;
            font-weight: 900;
            border-radius: 10px;
        }

        .xg-visual-tag {
            font-size: 10px;
            color: var(--xg-gold-light);
            font-weight: 800;
            letter-spacing: 1.5px;
        }

        .xg-visual-main h3 {
            color: #ffffff;
            font-size: 25px;
            margin: 0 0 10px;
        }

        .xg-visual-main > p {
            color: #cbd5e1;
            font-size: 13px;
            line-height: 1.7;
            margin-bottom: 25px;
        }

        .xg-visual-courses {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }

        .xg-visual-course {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 14px 11px;
            background: rgba(255,255,255,0.09);
            border: 1px solid rgba(255,255,255,0.09);
            border-radius: 9px;
            color: #ffffff;
            font-size: 12px;
            font-weight: 600;
        }

        .xg-visual-course span {
            color: var(--xg-gold-light);
            font-size: 19px;
            flex-shrink: 0;
        }

        .xg-visual-bottom {
            border-top: 1px solid rgba(255,255,255,0.15);
            margin-top: 24px;
            padding-top: 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }

        .xg-visual-bottom strong {
            color: var(--xg-gold-light);
            font-size: 13px;
        }

        .xg-visual-bottom small {
            color: #cbd5e1;
            font-size: 11px;
        }

        /* TRAINING HIGHLIGHTS */

        .xg-highlights {
            background: #ffffff;
            padding: 28px 0;
            box-shadow: 0 5px 25px rgba(16,36,58,0.07);
        }

        .xg-highlights-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 25px;
        }

        .xg-highlight {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 10px 20px;
            border-right: 1px solid #e6eaf0;
        }

        .xg-highlight:last-child {
            border-right: none;
        }

        .xg-highlight-icon {
            width: 48px;
            height: 48px;
            flex-shrink: 0;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #f8f0dd;
            color: #9b741c;
            border-radius: 10px;
            font-size: 23px;
        }

        .xg-highlight h4 {
            color: var(--xg-navy);
            font-size: 14px;
            margin: 0 0 5px;
        }

        .xg-highlight p {
            color: #77818e;
            font-size: 12px;
            margin: 0;
            line-height: 1.5;
        }

        /* GENERAL SECTIONS */

        .section {
            padding: 85px 0;
        }

        .section-heading {
            max-width: 720px;
            margin: 0 auto 45px;
            text-align: center;
        }

        .section-heading .eyebrow {
            color: #a47a19;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 2px;
        }

        .section-heading h2 {
            color: var(--xg-navy);
            font-size: clamp(27px, 3vw, 36px);
            font-weight: 800;
            margin: 12px 0;
        }

        .section-heading p {
            color: var(--xg-text);
            line-height: 1.8;
            font-size: 15px;
        }

        /* ABOUT */

        .about-section {
            background: #f7f8fa;
        }

        .about-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 22px;
        }

        .about-card {
            background: #ffffff;
            padding: 30px;
            border-radius: 10px;
            border: 1px solid #e8edf2;
            border-bottom: 3px solid var(--xg-gold);
            box-shadow: 0 6px 22px rgba(16,36,58,0.04);
            transition: transform 0.3s ease,
                        box-shadow 0.3s ease;
        }

        .about-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 12px 28px rgba(16,36,58,0.09);
        }

        .about-card h3 {
            color: var(--xg-navy);
            font-size: 19px;
            margin: 0 0 12px;
        }

        .about-card p {
            color: var(--xg-text);
            line-height: 1.8;
            font-size: 14px;
            margin-bottom: 0;
        }

        /* COURSES */

        .courses-section {
            background: #ffffff;
        }

        .course-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
            gap: 25px;
            margin-top: 35px;
        }

        .course-card {
            background: #ffffff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 5px 22px rgba(16,36,58,0.07);
            border: 1px solid #e8edf2;
            transition: transform 0.3s ease,
                        box-shadow 0.3s ease;
            display: flex;
            flex-direction: column;
        }

        .course-card:hover {
            transform: translateY(-7px);
            box-shadow: 0 15px 32px rgba(16,36,58,0.13);
        }

        .course-image {
            width: 100%;
            height: 210px;
            object-fit: cover;
            display: block;
            background: #e8edf2;
        }

        .course-card-content {
            padding: 23px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .course-category {
            display: inline-block;
            width: fit-content;
            background: #f8f0dd;
            color: #8a671b;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 800;
            margin-bottom: 13px;
        }

        .course-card h3 {
            color: var(--xg-navy);
            font-size: 19px;
            line-height: 1.4;
            margin: 0 0 12px;
        }

        .course-card p {
            color: #626b75;
            line-height: 1.7;
            font-size: 14px;
            margin-bottom: 15px;
        }

        .course-duration {
            color: #555;
            font-size: 13px;
            margin-bottom: 18px;
        }

        .course-actions {
            display: flex;
            gap: 10px;
            margin-top: auto;
        }

        .course-link {
            display: inline-block;
            flex: 1;
            background: var(--xg-navy);
            color: #ffffff;
            padding: 12px 10px;
            text-align: center;
            text-decoration: none;
            border-radius: 6px;
            font-weight: 700;
            font-size: 12px;
            transition: all 0.3s ease;
        }

        .course-link:hover {
            background: var(--xg-gold);
            color: var(--xg-navy);
        }

        .apply-course-link {
            background: var(--xg-gold);
            color: var(--xg-navy);
        }

        .apply-course-link:hover {
            background: var(--xg-navy);
            color: #ffffff;
        }

        .course-empty {
            text-align: center;
            padding: 35px;
            background: #f3f5f8;
            border-radius: 10px;
            grid-column: 1 / -1;
        }

        /* ADMISSIONS BANNER */

        .admission-banner {
            background: linear-gradient(110deg, #10243a, #1b3b5c);
            padding: 55px 0;
            color: #ffffff;
            position: relative;
            overflow: hidden;
        }

        .banner-content {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 25px;
        }

        .banner-content h2 {
            color: #ffffff;
            font-size: 28px;
            margin: 0 0 10px;
        }

        .banner-content p {
            color: #d5dce6;
            margin: 0;
            line-height: 1.7;
        }

        .admission-banner .btn {
            background: var(--xg-gold);
            color: var(--xg-navy);
            padding: 14px 25px;
            border-radius: 6px;
            text-decoration: none;
            font-weight: 800;
            white-space: nowrap;
        }

        .admission-banner .btn:hover {
            background: var(--xg-gold-light);
        }

        /* CONTACT */

        .contact-section {
            background: #f7f8fa;
        }

        .contact-details {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px;
            margin-top: 35px;
        }

        .contact-card {
            background: #ffffff;
            border: 1px solid #e6eaf0;
            border-bottom: 3px solid var(--xg-gold);
            border-radius: 10px;
            padding: 25px 20px;
            text-align: center;
            box-shadow: 0 6px 20px rgba(16,36,58,0.05);
        }

        .contact-card h3 {
            color: var(--xg-navy);
            font-size: 16px;
            margin: 0 0 10px;
        }

        .contact-card p,
        .contact-card a {
            color: var(--xg-text);
            font-size: 14px;
            line-height: 1.7;
            margin: 0;
            overflow-wrap: anywhere;
        }

        .contact-card a {
            color: var(--xg-navy-light);
            font-weight: 700;
            text-decoration: none;
        }

        .contact-card a:hover {
            color: #a47a19;
            text-decoration: underline;
        }

        /* FOOTER */

        .site-footer {
            background: #0b1d30;
            color: #ffffff;
            padding: 45px 0;
            text-align: center;
        }

        .site-footer h3 {
            color: #ffffff;
            margin-bottom: 12px;
        }

        .site-footer p {
            color: #c5ced9;
            font-size: 13px;
            line-height: 1.8;
        }

        .footer-contact {
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px 25px;
            margin: 18px 0;
        }

        .footer-contact p {
            margin: 0;
        }

        .footer-contact a {
            color: var(--xg-gold-light);
            text-decoration: none;
        }

        .footer-contact a:hover {
            color: #ffffff;
            text-decoration: underline;
        }

        /* TABLET AND MOBILE */

        @media(max-width: 850px) {

            .site-header .nav-container {
                min-height: 85px;
                padding-top: 8px;
                padding-bottom: 8px;
                flex-direction: row;
                align-items: center;
            }

            .site-header .brand-logo {
                width: 64px;
                height: 64px;
            }

            .brand-text strong {
                font-size: 13px;
            }

            .brand-text small {
                font-size: 8px;
            }

            .mobile-menu-toggle {
                display: block;
            }

            .site-header .navigation {
                display: flex;
                flex-direction: column;
                align-items: stretch;
                justify-content: flex-start;
                gap: 0;
                position: absolute;
                top: 100%;
                left: 0;
                right: 0;
                width: 100%;
                max-height: 0;
                overflow: hidden;
                visibility: hidden;
                opacity: 0;
                background: #ffffff;
                padding: 0 20px;
                box-shadow: 0 12px 20px rgba(16,36,58,0.12);
                border-top: 2px solid var(--xg-gold);
                transition:
                    max-height 0.35s ease,
                    opacity 0.25s ease,
                    padding 0.35s ease,
                    visibility 0.35s ease;
            }

            .site-header .navigation.active {
                max-height: 420px;
                visibility: visible;
                opacity: 1;
                padding: 12px 20px 20px;
            }

            .site-header .navigation a {
                display: block;
                padding: 13px 5px;
                border-bottom: 1px solid #edf0f4;
                font-size: 14px;
            }

            .site-header .navigation a:not(.login-link)::after {
                display: none;
            }

            .site-header .navigation .login-link {
                text-align: center;
                margin-top: 12px;
                padding: 13px;
                border-bottom: none;
            }

            .xg-hero-container {
                grid-template-columns: 1fr;
                gap: 45px;
            }

            .xg-hero-content {
                max-width: 700px;
            }

            .xg-hero-visual {
                min-height: auto;
            }

            .xg-visual-main {
                max-width: 600px;
            }

            .about-grid {
                grid-template-columns: 1fr 1fr;
            }

            .contact-details {
                grid-template-columns: 1fr;
                max-width: 560px;
                margin-left: auto;
                margin-right: auto;
            }
        }

        @media(max-width: 650px) {

            .site-header .container {
                width: 92%;
            }

            .site-header .brand-logo {
                width: 58px;
                height: 58px;
            }

            .brand-text strong {
                font-size: 12px;
            }

            .brand-text small {
                font-size: 7px;
            }

            .xg-hero {
                padding: 65px 0;
            }

            .xg-hero h1 {
                font-size: 39px;
            }

            .xg-hero-description {
                font-size: 14px;
            }

            .xg-hero-actions {
                flex-direction: column;
            }

            .xg-btn {
                width: 100%;
                box-sizing: border-box;
            }

            .xg-visual-main {
                padding: 22px;
            }

            .xg-visual-courses {
                grid-template-columns: 1fr 1fr;
            }

            .xg-highlights-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .xg-highlight {
                border-right: none;
                border-bottom: 1px solid #e6eaf0;
                padding: 13px 5px;
            }

            .xg-highlight:last-child {
                border-bottom: none;
            }

            .about-grid {
                grid-template-columns: 1fr;
            }

            .section {
                padding: 60px 0;
            }

            .course-grid {
                grid-template-columns: 1fr;
            }

            .course-actions {
                flex-direction: column;
            }

            .banner-content {
                flex-direction: column;
                align-items: flex-start;
            }

            .banner-content h2 {
                font-size: 24px;
            }

            .footer-contact {
                flex-direction: column;
                gap: 8px;
            }
        }

        /* ACCESSIBILITY */

        .site-header a:focus-visible,
        .mobile-menu-toggle:focus-visible,
        .xg-btn:focus-visible,
        .course-link:focus-visible {
            outline: 3px solid var(--xg-gold);
            outline-offset: 4px;
        }

        @media(prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>

</head>

<body>

<?php require_once __DIR__ . '/includes/preloader.php'; ?>

<!-- HEADER -->

<header class="site-header">

    <div class="container nav-container">

        <a href="<?= e($baseUrl) ?>"
           class="brand"
           aria-label="Xponent  Technical Training College home">

            <img
                src="<?= e($baseUrl) ?>assets/images/dccp-africa-logo.webp"
                alt="DCCP Africa logo"
                class="brand-logo"
                width="76"
                height="76"
            >

            <span class="brand-text">
                <strong>XPONENT </strong>
                <small>TECHNICAL TRAINING COLLEGE</small>
            </span>

        </a>

        <button
            type="button"
            class="mobile-menu-toggle"
            id="mobileMenuToggle"
            aria-label="Open navigation menu"
            aria-expanded="false"
            aria-controls="mainNavigation"
        >
            <span></span>
            <span></span>
            <span></span>
        </button>

        <nav class="navigation" id="mainNavigation" aria-label="Main navigation">

            <a href="<?= e($baseUrl) ?>">Home</a>

            <!-- Same-page links: do not reload the homepage -->
            <a href="#about">About Us</a>

            <a href="#courses">Courses</a>

            <a href="#contact">Contact</a>

            <a href="<?= e($baseUrl) ?>student/login.php" class="login-link">
                Student Portal
            </a>

        </nav>

    </div>

</header>

<main>

<!-- HERO SECTION -->

<section class="xg-hero">

    <div class="container xg-hero-container">

        <div class="xg-hero-content">

            <span class="xg-hero-label">
                Welcome to Xponent Technical Training College
            </span>

            <h1>
                Build Your Skills.<br>
                <span>Shape Your Future.</span>
            </h1>

            <p class="xg-hero-description">
                Discover practical, professional and technical
                training designed to equip you with the knowledge
                and skills needed to pursue your career ambitions.
                Your journey towards a brighter future starts here.
            </p>

            <div class="xg-hero-actions">

                <a href="<?= e($baseUrl) ?>admissions/apply.php"
                   class="xg-btn xg-btn-primary">
                    Apply for Admission
                </a>

                <a href="#courses"
                   class="xg-btn xg-btn-outline">
                    Explore Our Courses
                </a>

            </div>

        </div>

        <div class="xg-hero-visual">

            <div class="xg-visual-main">

                <div class="xg-visual-top">

                    <div class="xg-visual-logo">X</div>

                    <span class="xg-visual-tag">
                        LEARN • GROW • SUCCEED
                    </span>

                </div>

                <h3>Discover Your Potential</h3>

                <p>
                    Explore practical training programmes
                    designed to develop knowledge, skills
                    and professional confidence.
                </p>

                <div class="xg-visual-courses">

                    <div class="xg-visual-course">
                        <span>⌨</span>
                        ICT & Computer Studies
                    </div>

                    <div class="xg-visual-course">
                        <span>🚗</span>
                        Driving School
                    </div>

                    <div class="xg-visual-course">
                        <span>✦</span>
                        Beauty & Cosmetics
                    </div>

                    <div class="xg-visual-course">
                        <span>✝</span>
                        Theology
                    </div>

                    <div class="xg-visual-course">
                        <span>⌘</span>
                        Web Development
                    </div>

                    <div class="xg-visual-course">
                        <span>◈</span>
                        Cybersecurity
                    </div>

                </div>

                <div class="xg-visual-bottom">

                    <strong>XPONENT </strong>

                    <small>Technical Training College</small>

                </div>

            </div>

        </div>

    </div>

</section>

<!-- TRAINING HIGHLIGHTS -->

<section class="xg-highlights">

    <div class="container xg-highlights-grid">

        <div class="xg-highlight">

            <div class="xg-highlight-icon">✦</div>

            <div>
                <h4>Practical Learning</h4>
                <p>Develop knowledge through skills-focused training.</p>
            </div>

        </div>

        <div class="xg-highlight">

            <div class="xg-highlight-icon">▣</div>

            <div>
                <h4>Career Development</h4>
                <p>Build competencies for professional opportunities.</p>
            </div>

        </div>

        <div class="xg-highlight">

            <div class="xg-highlight-icon">✓</div>

            <div>
                <h4>Learner Support</h4>
                <p>Take your learning journey with confidence.</p>
            </div>

        </div>

    </div>

</section>

<!-- ABOUT SECTION -->

<section class="section about-section" id="about">

    <div class="container">

        <div class="section-heading">

            <span class="eyebrow">WHO WE ARE</span>

            <h2>Welcome to Xponent Technical Training College</h2>

            <p>
                We aim to equip learners with practical skills,
                technical knowledge and professional competencies
                for career and personal development.
            </p>

        </div>

        <div class="about-grid">

            <div class="about-card">

                <h3>Our Mission</h3>

                <p>
                    To provide quality, practical and relevant
                    technical training that empowers learners
                    with skills and knowledge for their future.
                </p>

            </div>

            <div class="about-card">

                <h3>Our Vision</h3>

                <p>
                    To become a respected centre of technical
                    and professional skills development.
                </p>

            </div>

            <div class="about-card">

                <h3>Our Commitment</h3>

                <p>
                    To support learners through accessible,
                    skills-focused and career-oriented education.
                </p>

            </div>

        </div>

    </div>

</section>

<!-- COURSES SECTION -->

<section class="section courses-section" id="courses">

    <div class="container">

        <div class="section-heading">

            <span class="eyebrow">LEARN WITH US</span>

            <h2>Our Courses and Programmes</h2>

            <p>
                Explore our training programmes and find
                a course that matches your interests,
                ambitions and career goals.
            </p>

        </div>

        <div class="course-grid">

            <?php foreach ($courses as $course): ?>

                <article class="course-card">

                    <?php
                    $imagePath = $course['image_path'] ?? '';
                    $imagePath = str_replace('\\', '/', $imagePath);

                    $validImage = (
                        $imagePath !== '' &&
                        strpos($imagePath, 'assets/images/courses/') === 0 &&
                        !preg_match('/\.\./', $imagePath)
                    );
                    ?>

                    <?php if ($validImage): ?>

                        <img
                            class="course-image"
                            src="<?= e($baseUrl . $imagePath) ?>"
                            alt="<?= e($course['course_name']) ?>"
                            loading="lazy"
                            onerror="this.style.display='none';"
                        >

                    <?php else: ?>

                        <div
                            class="course-image"
                            role="img"
                            aria-label="Course image unavailable"
                            style="display:flex;align-items:center;justify-content:center;color:#526174;font-weight:bold;"
                        >
                            Course Image
                        </div>

                    <?php endif; ?>

                    <div class="course-card-content">

                        <span class="course-category">
                            <?= e($course['course_category']) ?>
                        </span>

                        <h3>
                            <?= e($course['course_name']) ?>
                        </h3>

                        <p>
                            <?= e($course['course_description'] ?? '') ?>
                        </p>

                        <?php if (!empty($course['duration'])): ?>

                            <div class="course-duration">
                                <strong>Duration:</strong>
                                <?= e($course['duration']) ?>
                            </div>

                        <?php endif; ?>

                        <div class="course-actions">

                            <a
                                href="<?= e($baseUrl) ?>courses/details.php?id=<?= (int)$course['id'] ?>"
                                class="course-link"
                            >
                                View Details
                            </a>

                            <a
                                href="<?= e($baseUrl) ?>admissions/apply.php?course_id=<?= (int)$course['id'] ?>"
                                class="course-link apply-course-link"
                            >
                                Apply Now
                            </a>

                        </div>

                    </div>

                </article>

            <?php endforeach; ?>

            <?php if (empty($courses)): ?>

                <div class="course-empty">

                    <h3>No courses available</h3>

                    <p>
                        Please check again later for available programmes.
                    </p>

                </div>

            <?php endif; ?>

        </div>

    </div>

</section>

<!-- ADMISSIONS BANNER -->

<section class="admission-banner">

    <div class="container banner-content">

        <div>

            <h2>Ready to Begin Your Journey?</h2>

            <p>
                Take the next step towards your future.
                Explore our programmes and apply for admission.
            </p>

        </div>

        <a href="<?= e($baseUrl) ?>admissions/apply.php" class="btn">
            Apply for Admission
        </a>

    </div>

</section>

<!-- CONTACT SECTION -->

<section class="section contact-section" id="contact">

    <div class="container">

        <div class="section-heading">

            <span class="eyebrow">GET IN TOUCH</span>

            <h2>Contact Xponent Technical Training College</h2>

            <p>
                Interested in joining our college?
                Contact our admissions office for more information
                about our courses and application process.
            </p>

        </div>

        <div class="contact-details">

            <div class="contact-card">

                <h3>Postal Address</h3>

                <p>
                    P.O. Box 78-20321<br>
                    Rumuruti, Kenya
                </p>

            </div>

            <div class="contact-card">

                <h3>Email Address</h3>

                <p>
                    <a href="mailto:xponentvtc@gmail.com">
                        xponentvtc@gmail.com
                    </a>
                </p>

            </div>

            <div class="contact-card">

                <h3>Telephone</h3>

                <p>
                    <a href="tel:+254706658719">
                        +254 706 658 719
                    </a>
                </p>

            </div>

        </div>

    </div>

</section>

</main>

<!-- FOOTER -->

<footer class="site-footer">

    <div class="container">

        <h3>
            Xponent  Technical Training College
        </h3>

        <p>
            Building skills. Creating opportunities.
        </p>

        <div class="footer-contact">

            <p>
                P.O. Box 78-20321, Rumuruti, Kenya
            </p>

            <p>
                Email:
                <a href="mailto:xponentvtc@gmail.com">
                    xponentvtc@gmail.com
                </a>
            </p>

            <p>
                Tel:
                <a href="tel:+254706658719">
                    +254 706 658 719
                </a>
            </p>

        </div>

        <p>
            &copy; <?= date('Y') ?>
            Xponent Technical Training College.
            All rights reserved.
        </p>

    </div>

</footer>

<!-- MOBILE MENU JAVASCRIPT -->

<script>
document.addEventListener('DOMContentLoaded', function () {

    const menuButton = document.getElementById('mobileMenuToggle');
    const navigation = document.getElementById('mainNavigation');

    if (!menuButton || !navigation) {
        return;
    }

    function openMenu() {

        navigation.classList.add('active');
        menuButton.classList.add('active');

        menuButton.setAttribute('aria-expanded', 'true');
        menuButton.setAttribute('aria-label', 'Close navigation menu');
    }

    function closeMenu() {

        navigation.classList.remove('active');
        menuButton.classList.remove('active');

        menuButton.setAttribute('aria-expanded', 'false');
        menuButton.setAttribute('aria-label', 'Open navigation menu');
    }

    menuButton.addEventListener('click', function () {

        const isOpen = navigation.classList.contains('active');

        if (isOpen) {
            closeMenu();
        } else {
            openMenu();
        }

    });

    navigation.querySelectorAll('a').forEach(function (link) {

        link.addEventListener('click', closeMenu);

    });

    document.addEventListener('click', function (event) {

        if (
            !navigation.contains(event.target) &&
            !menuButton.contains(event.target)
        ) {
            closeMenu();
        }

    });

    window.addEventListener('resize', function () {

        if (window.innerWidth > 850) {
            closeMenu();
        }

    });

    document.addEventListener('keydown', function (event) {

        if (
            event.key === 'Escape' &&
            navigation.classList.contains('active')
        ) {
            closeMenu();
            menuButton.focus();
        }

    });

});
</script>

</body>
</html>
