<?xml version="1.0" encoding="UTF-8"?>
<!--
	Magnero SEO: XML site haritalarının tarayıcı görünümü (Türkçe).

	Yalnız bir sunumdur. Site haritası arama motorları için düz XML olarak kalır; dosyadaki xml-stylesheet
	yönergesini izleyen bir tarayıcı XML ağacı yerine bu sayfayı gösterir. XSLT 1.0, betik yok, başka bir
	adresten yazı tipi, görsel veya stil dosyası yok, import yok. Site haritasındaki her değer xsl:value-of ya da
	öznitelik değer şablonuyla sayfaya girer, yani işlemci onu kaçırır; hiçbir şey işaretleme olarak okunmaz.
	Stil bloğu sitemap-en.xsl ve sitemap-tr.xsl içinde aynıdır (bir test eşitliği korur); yalnız sözcükler değişir.
-->
<xsl:stylesheet version="1.0"
	xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
	xmlns:sm="http://www.sitemaps.org/schemas/sitemap/0.9"
	xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"
	exclude-result-prefixes="sm image">

	<xsl:output method="html" encoding="UTF-8" indent="yes" doctype-system="about:legacy-compat"/>

	<xsl:decimal-format name="count" decimal-separator="," grouping-separator="."/>

	<xsl:template match="/">
		<html lang="tr">
			<head>
				<meta charset="UTF-8"/>
				<meta name="viewport" content="width=device-width, initial-scale=1"/>
				<title>
					<xsl:text>XML Site Haritası · Magnero SEO</xsl:text>
				</title>
				<style>
					:root {
						--ink: #0b1e43;
						--primary: #42686e;
						--bg: #f5f6f9;
						--surface: #fff;
						--text: #3a3e48;
						--muted: #6a6e78;
						--border: #dce1e7;
						--soft: #eef3f3;
						--accent: #f98461;
						--focus: #42686e;
						--font: Manrope, "Segoe UI", system-ui, -apple-system, BlinkMacSystemFont, Roboto, "Helvetica Neue", Arial, sans-serif;
					}
					* { box-sizing: border-box; }
					html { -webkit-text-size-adjust: 100%; }
					body {
						margin: 0;
						background: var(--bg);
						color: var(--text);
						font: 15px/1.55 var(--font);
					}
					a { color: var(--primary); text-decoration: none; overflow-wrap: anywhere; }
					a:hover { color: var(--ink); text-decoration: underline; }
					a:focus-visible, summary:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: 4px; }
					.bar { background: var(--ink); color: #fff; }
					.bar-in { display: flex; align-items: center; gap: 12px; max-width: 1080px; margin: 0 auto; padding: 14px 24px; }
					.mark { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 9px; background: var(--accent); color: var(--ink); font-size: 16px; font-weight: 800; line-height: 1; }
					.brand { font-size: 15px; font-weight: 800; letter-spacing: 0.01em; }
					.kind { margin-inline-start: auto; color: #b7c6d5; font-size: 13px; font-weight: 600; }
					.wrap { max-width: 1080px; margin: 0 auto; padding: 32px 24px 24px; }
					h1 { margin: 0 0 6px; color: var(--ink); font-size: 28px; line-height: 1.2; font-weight: 800; }
					.lead { margin: 0 0 20px; max-width: 62ch; color: var(--muted); }
					.stats { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 20px; padding: 0; list-style: none; }
					.stat { min-width: 140px; padding: 12px 16px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); }
					.stat b { display: block; color: var(--ink); font-size: 22px; line-height: 1.2; font-weight: 800; }
					.stat span { color: var(--muted); font-size: 13px; }
					.card { border: 1px solid var(--border); border-radius: 12px; background: var(--surface); box-shadow: 0 4px 20px #162e3210; overflow: hidden; }
					.head, .row { display: grid; grid-template-columns: 56px minmax(0, 1fr) 150px; gap: 16px; align-items: start; padding: 12px 20px; }
					.images .head, .images .row { grid-template-columns: 56px minmax(0, 1fr) 150px 130px; }
					.head { background: var(--soft); border-bottom: 1px solid var(--border); color: var(--muted); font-size: 12px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; }
					.rows { margin: 0; padding: 0; list-style: none; }
					.row { border-top: 1px solid var(--border); }
					.rows .row:first-child { border-top: 0; }
					.row:hover { background: var(--bg); }
					.n { color: var(--muted); font-variant-numeric: tabular-nums; }
					.loc { min-width: 0; overflow-wrap: anywhere; }
					.when { color: var(--text); font-variant-numeric: tabular-nums; }
					.when small { display: block; color: var(--muted); font-size: 12px; }
					.none { color: var(--muted); }
					.label { display: none; color: var(--muted); font-size: 12px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; }
					details { margin-top: 6px; }
					summary { color: var(--primary); font-size: 13px; font-weight: 600; cursor: pointer; }
					details ul { margin: 6px 0 0; padding-inline-start: 18px; color: var(--muted); font-size: 13px; }
					.foot { max-width: 1080px; margin: 0 auto; padding: 0 24px 32px; color: var(--muted); font-size: 13px; }
					@media (max-width: 720px) {
						.bar-in { padding: 12px 16px; }
						.wrap { padding: 24px 16px 16px; }
						.foot { padding: 0 16px 24px; }
						h1 { font-size: 24px; }
						.stat { flex: 1 1 140px; }
						.head { display: none; }
						.row, .images .row { display: block; padding: 14px 16px; }
						.n { display: none; }
						.when { margin-top: 6px; }
						.when small { display: inline; margin-inline-start: 6px; }
						.label { display: block; }
						.images .row .count { margin-top: 6px; }
					}
					@media (max-width: 360px) {
						.kind { display: none; }
						.stat { min-width: 0; }
					}
				</style>
			</head>
			<body>
				<div class="bar">
					<div class="bar-in">
						<span class="mark" aria-hidden="true">M</span>
						<span class="brand">Magnero SEO</span>
						<span class="kind">XML Site Haritası</span>
					</div>
				</div>
				<main class="wrap">
					<xsl:choose>
						<xsl:when test="sm:sitemapindex">
							<xsl:apply-templates select="sm:sitemapindex"/>
						</xsl:when>
						<xsl:when test="sm:urlset">
							<xsl:apply-templates select="sm:urlset"/>
						</xsl:when>
						<xsl:otherwise>
							<h1>XML Site Haritası</h1>
							<p class="lead">Bu dosya, bu sayfanın gösterebileceği bir site haritası değil.</p>
						</xsl:otherwise>
					</xsl:choose>
				</main>
				<div class="foot">
					<xsl:text>Bu sayfa yalnızca okunaklı bir görünümdür. Arama motorları bu adresin XML’ini olduğu gibi okur.</xsl:text>
				</div>
			</body>
		</html>
	</xsl:template>

	<!-- Bir site haritası dizini: alt site haritası dosyaları. -->
	<xsl:template match="sm:sitemapindex">
		<h1>Site haritası dizini</h1>
		<p class="lead">Bu sitenin site haritası dosyaları. Arama motorları sayfaları bulmak için her birini açar.</p>
		<ul class="stats">
			<li class="stat">
				<b><xsl:value-of select="format-number(count(sm:sitemap), '#.##0', 'count')"/></b>
				<span>site haritası dosyası</span>
			</li>
		</ul>
		<div class="card">
			<div class="head">
				<span>#</span>
				<span>Site haritası</span>
				<span>Son güncelleme</span>
			</div>
			<ol class="rows">
				<xsl:for-each select="sm:sitemap">
					<li class="row">
						<span class="n"><xsl:value-of select="position()"/></span>
						<span class="loc">
							<xsl:call-template name="address">
								<xsl:with-param name="value" select="sm:loc"/>
							</xsl:call-template>
						</span>
						<span class="when">
							<xsl:call-template name="moment">
								<xsl:with-param name="value" select="sm:lastmod"/>
							</xsl:call-template>
						</span>
					</li>
				</xsl:for-each>
			</ol>
		</div>
	</xsl:template>

	<!-- Bir urlset: tek site haritası dosyasındaki sayfalar. -->
	<xsl:template match="sm:urlset">
		<h1>Site haritası</h1>
		<p class="lead">Bu site haritası dosyasındaki sayfalar, arama motorlarının okuduğu sırayla.</p>
		<ul class="stats">
			<li class="stat">
				<b><xsl:value-of select="format-number(count(sm:url), '#.##0', 'count')"/></b>
				<span>URL</span>
			</li>
			<xsl:if test="sm:url/image:image">
				<li class="stat">
					<b><xsl:value-of select="format-number(count(sm:url/image:image), '#.##0', 'count')"/></b>
					<span>görsel</span>
				</li>
			</xsl:if>
		</ul>
		<div class="card">
			<xsl:if test="sm:url/image:image">
				<xsl:attribute name="class">card images</xsl:attribute>
			</xsl:if>
			<div class="head">
				<span>#</span>
				<span>URL</span>
				<span>Son güncelleme</span>
				<xsl:if test="sm:url/image:image">
					<span>Görseller</span>
				</xsl:if>
			</div>
			<ol class="rows">
				<xsl:for-each select="sm:url">
					<li class="row">
						<span class="n"><xsl:value-of select="position()"/></span>
						<span class="loc">
							<xsl:call-template name="address">
								<xsl:with-param name="value" select="sm:loc"/>
							</xsl:call-template>
						</span>
						<span class="when">
							<xsl:call-template name="moment">
								<xsl:with-param name="value" select="sm:lastmod"/>
							</xsl:call-template>
						</span>
						<xsl:if test="../sm:url/image:image">
							<span class="count">
								<xsl:choose>
									<xsl:when test="image:image">
										<details>
											<summary>
												<xsl:value-of select="count(image:image)"/>
												<xsl:text> görsel</xsl:text>
											</summary>
											<ul>
												<xsl:for-each select="image:image">
													<li>
														<xsl:call-template name="address">
															<xsl:with-param name="value" select="image:loc"/>
														</xsl:call-template>
													</li>
												</xsl:for-each>
											</ul>
										</details>
									</xsl:when>
									<xsl:otherwise>
										<span class="none">—</span>
									</xsl:otherwise>
								</xsl:choose>
							</span>
						</xsl:if>
					</li>
				</xsl:for-each>
			</ol>
		</div>
	</xsl:template>

	<!-- Bir adres: web adresiyse bağlantı, değilse düz metin. -->
	<xsl:template name="address">
		<xsl:param name="value"/>
		<xsl:choose>
			<xsl:when test="starts-with($value, 'https://') or starts-with($value, 'http://')">
				<a href="{$value}" rel="noopener"><xsl:value-of select="$value"/></a>
			</xsl:when>
			<xsl:otherwise>
				<xsl:value-of select="$value"/>
			</xsl:otherwise>
		</xsl:choose>
	</xsl:template>

	<!-- W3C tarih ya da tarih ve saat: önce gün, saat küçük yazıyla altında; yoksa tire. -->
	<xsl:template name="moment">
		<xsl:param name="value"/>
		<xsl:choose>
			<xsl:when test="string-length(normalize-space($value)) &gt; 10">
				<span class="label">Son güncelleme</span>
				<xsl:value-of select="substring(normalize-space($value), 1, 10)"/>
				<small><xsl:value-of select="substring(normalize-space($value), 12)"/></small>
			</xsl:when>
			<xsl:when test="string-length(normalize-space($value)) &gt; 0">
				<span class="label">Son güncelleme</span>
				<xsl:value-of select="normalize-space($value)"/>
			</xsl:when>
			<xsl:otherwise>
				<span class="none">—</span>
			</xsl:otherwise>
		</xsl:choose>
	</xsl:template>

</xsl:stylesheet>
