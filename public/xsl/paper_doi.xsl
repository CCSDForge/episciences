<xsl:stylesheet xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
                xmlns:php="http://php.net/xsl"
                version="1.0">

    <!--
        DOI of the paper, called from the context of the <record> element.
        The DOI is reserved at acceptance but only registered at publication:
        before that, https://doi.org/ cannot resolve it, so it is shown as text
        with a note instead of a link.
    -->
    <xsl:template name="paper-doi">
        <xsl:variable name="doi" select="string(episciences/doi)"/>
        <xsl:choose>
            <xsl:when test="episciences/status = 16">
                <a rel="noopener" target="_blank" href="https://doi.org/{$doi}">https://doi.org/<xsl:value-of select="$doi"/></a>
            </xsl:when>
            <xsl:otherwise>
                <span class="paper-doi-reserved">https://doi.org/<xsl:value-of select="$doi"/></span>
                <xsl:text> </xsl:text>
                <em class="paper-doi-reserved-note">(<xsl:value-of select="php:function('Ccsd_Tools::translate', 'DOI réservé, il sera activé lors de la publication')"/>)</em>
            </xsl:otherwise>
        </xsl:choose>
    </xsl:template>

</xsl:stylesheet>
