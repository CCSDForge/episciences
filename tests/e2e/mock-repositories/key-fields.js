const { JSDOM } = require('jsdom');

/**
 * Fields of a recorded answer that the application reads, to compare a recorded answer with the
 * answer of the real repository (tests/e2e/specs/15-repository-fixtures/).
 *
 * The answers are parsed as XML, so the order of the attributes, the namespace prefixes and the
 * indentation do not matter. What changes on every request (responseDate, date of the TEI export)
 * and what the application does not read (record datestamp, file sizes) is left out.
 */

const NS = {
    oai: 'http://www.openarchives.org/OAI/2.0/',
    dc: 'http://purl.org/dc/elements/1.1/',
    dcterms: 'http://purl.org/dc/terms/',
    arXivRaw: 'http://arxiv.org/OAI/arXivRaw/',
    tei: 'http://www.tei-c.org/ns/1.0',
    xml: 'http://www.w3.org/XML/1998/namespace',
};

const { DOMParser } = new JSDOM('').window;

/**
 * @param {string} xml
 * @returns {Document}
 */
function parse(xml) {
    const document = new DOMParser().parseFromString(xml, 'text/xml');
    if (document.getElementsByTagName('parsererror').length > 0) {
        throw new Error('The answer is not well-formed XML');
    }
    return document;
}

/**
 * @param {string|null} text
 * @returns {string}
 */
function normalize(text) {
    return (text || '').replace(/\s+/g, ' ').trim();
}

/**
 * @param {Element|Document} root
 * @param {string} namespace
 * @param {string} name
 * @returns {Element[]}
 */
function elements(root, namespace, name) {
    return [...root.getElementsByTagNameNS(namespace, name)];
}

/**
 * @param {Element|Document} root
 * @param {string} namespace
 * @param {string} name
 * @returns {string[]}
 */
function texts(root, namespace, name) {
    return elements(root, namespace, name).map(element => normalize(element.textContent));
}

/**
 * @param {Document} document
 * @returns {string}
 */
function oaiIdentifier(document) {
    const header = elements(document, NS.oai, 'header')[0];
    return header ? normalize(texts(header, NS.oai, 'identifier')[0]) : '';
}

/**
 * Dublin Core fields of an oai_dc answer
 * @param {Document} document
 * @returns {object}
 */
function oaiDcFields(document) {
    return {
        identifier: oaiIdentifier(document),
        title: texts(document, NS.dc, 'title'),
        creators: texts(document, NS.dc, 'creator'),
        descriptions: texts(document, NS.dc, 'description'),
        dates: texts(document, NS.dc, 'date'),
        identifiers: texts(document, NS.dc, 'identifier'),
        rights: texts(document, NS.dc, 'rights'),
        relations: texts(document, NS.dc, 'relation'),
    };
}

/**
 * @param {Document} document
 * @returns {object}
 */
function oaiDcTermsFields(document) {
    return {
        identifier: oaiIdentifier(document),
        title: texts(document, NS.dcterms, 'title'),
        creators: texts(document, NS.dcterms, 'creator'),
        // Embargo: end date of the embargo on the files
        available: texts(document, NS.dcterms, 'available'),
        licence: texts(document, NS.dcterms, 'licence'),
        identifiers: texts(document, NS.dcterms, 'identifier'),
    };
}

/**
 * @param {Document} document
 * @returns {object}
 */
function arXivRawFields(document) {
    return {
        identifier: oaiIdentifier(document),
        id: texts(document, NS.arXivRaw, 'id'),
        title: texts(document, NS.arXivRaw, 'title'),
        authors: texts(document, NS.arXivRaw, 'authors'),
        license: texts(document, NS.arXivRaw, 'license'),
        abstract: texts(document, NS.arXivRaw, 'abstract'),
        // Versions offered to the author (Episciences_Submit::assertArxivRequestedVersion())
        versions: elements(document, NS.arXivRaw, 'version').map(version => ({
            version: version.getAttribute('version'),
            date: normalize(texts(version, NS.arXivRaw, 'date')[0]),
        })),
    };
}

/**
 * Names of the organisations of the TEI, by xml:id
 * @param {Document} document
 * @returns {Map<string, string>}
 */
function organisationNames(document) {
    const names = new Map();
    for (const org of elements(document, NS.tei, 'org')) {
        const name = elements(org, NS.tei, 'orgName').find(orgName => !orgName.hasAttribute('type'));
        names.set(org.getAttributeNS(NS.xml, 'id'), normalize(name ? name.textContent : ''));
    }
    return names;
}

/**
 * Fields of the document described by a HAL TEI (tei:biblFull): the TEI header describes the export,
 * its date and licence change with each export
 * @param {Document} document
 * @returns {object}
 */
function teiFields(document) {
    const biblFull = elements(document, NS.tei, 'biblFull')[0];
    if (!biblFull) {
        return { identifier: oaiIdentifier(document), document: null };
    }
    const titleStmt = elements(biblFull, NS.tei, 'titleStmt')[0];
    const organisations = organisationNames(document);
    const idnos = type =>
        elements(biblFull, NS.tei, 'idno')
            .filter(idno => idno.getAttribute('type') === type)
            .map(idno => normalize(idno.textContent));

    return {
        identifier: oaiIdentifier(document),
        halId: [...new Set(idnos('halId'))],
        doi: [...new Set(idnos('doi'))],
        title: texts(titleStmt, NS.tei, 'title'),
        authors: elements(titleStmt, NS.tei, 'author').map(author => ({
            name: normalize(elements(author, NS.tei, 'persName')[0]?.textContent),
            orcid: elements(author, NS.tei, 'idno')
                .filter(idno => idno.getAttribute('type') === 'ORCID')
                .map(idno => normalize(idno.textContent)),
            affiliations: elements(author, NS.tei, 'affiliation').map(affiliation =>
                organisations.get((affiliation.getAttribute('ref') || '').replace('#', ''))
            ),
        })),
        licences: elements(biblFull, NS.tei, 'licence').map(licence => licence.getAttribute('target')),
        keywords: texts(biblFull, NS.tei, 'term'),
        relatedItems: elements(biblFull, NS.tei, 'relatedItem').map(item => ({
            type: item.getAttribute('type'),
            target: item.getAttribute('target'),
        })),
    };
}

const EXTRACTORS = {
    oai_dc: oaiDcFields,
    oai_dcterms: oaiDcTermsFields,
    arXivRaw: arXivRawFields,
    'xml-tei': teiFields,
};

/**
 * Fields the application reads from an OAI-PMH GetRecord answer
 * @param {string} xml
 * @param {string} metadataPrefix
 * @returns {object}
 */
function keyFields(xml, metadataPrefix) {
    const extract = EXTRACTORS[metadataPrefix];
    if (!extract) {
        throw new Error(`No key fields for the metadata format ${metadataPrefix}`);
    }
    return extract(parse(xml));
}

module.exports = { keyFields };
