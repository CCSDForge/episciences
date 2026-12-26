<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Episciences\AppRegistry;
use Episciences_Mail_Template;
use Episciences_Mail_TemplatesManager;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Throwable;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;

/**
 * Variants of a mail template: a journal adds them next to the template, and chooses one when it sends the mail.
 *
 * Every lookup is limited to the variants of one journal. A variant is changed and deleted as any custom template
 * (see Episciences_Mail_Template).
 */
final class TemplateVariantManager
{
    public const int MAX_VARIANTS = 10;

    /** @var list<string> keys of the default templates that can have variants */
    public const array VARIANT_ENABLED_KEYS = [Episciences_Mail_TemplatesManager::TYPE_PAPER_REFUSED];

    public function __construct(private readonly Zend_Db_Adapter_Abstract $db)
    {
    }

    /**
     * @param string $baseKey key of the default template
     * @return list<Episciences_Mail_Template> in the order of their creation
     */
    public function findForJournal(string $baseKey, int $rvid): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->fetchAll($this->variantsQuery($baseKey, $rvid));

        return array_map(Episciences_Mail_Template::fromRow(...), $rows);
    }

    /**
     * @param string $baseKey key of the default template
     */
    public function findOneForJournal(int $id, string $baseKey, int $rvid): ?Episciences_Mail_Template
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->db->fetchRow($this->variantsQuery($baseKey, $rvid)->where('variant.ID = ?', $id));

        return $row === false ? null : Episciences_Mail_Template::fromRow($row);
    }

    /**
     * Whether variants can be added to a template: a default one, shared by all journals
     */
    public static function acceptsVariants(Episciences_Mail_Template $template): bool
    {
        return !$template->isCustom() && in_array($template->getKey(), self::VARIANT_ENABLED_KEYS, true);
    }

    /**
     * Create a variant of a default template for a journal, with its texts in each language.
     *
     * The parent row is locked: simultaneous creations cannot exceed the limit, nor overwrite each other's texts
     * in the translation files. The texts are written before the commit, and removed if anything fails.
     *
     * @param array{name: array<string, string>, subject: array<string, string>, body: array<string, string>} $texts field => language => text
     * @throws InvalidArgumentException when the template cannot have variants
     * @throws OverflowException when the journal already has the maximum number of variants
     * @throws RuntimeException when the variant could not be saved
     */
    public function create(Episciences_Mail_Template $parent, int $rvid, string $rvcode, RefusalType $refusalType, array $texts): Episciences_Mail_Template
    {
        if (!self::acceptsVariants($parent)) {
            throw new InvalidArgumentException('This template cannot have variants');
        }

        $baseKey = (string)$parent->getKey();
        $parentId = (int)$parent->getId();

        $variant = clone $parent;
        $variant->setParentid($parentId)
            ->setRvid($rvid)
            ->setRvcode($rvcode)
            ->setName($texts['name'])
            ->setSubject($texts['subject'])
            ->setBody($texts['body'])
            ->setIsVariant(true)
            ->setRefusalType($refusalType);

        $key = null;
        $this->db->beginTransaction();

        try {
            $this->db->fetchOne($this->db->select()->from(T_MAIL_TEMPLATES, 'ID')->where('ID = ?', $parentId)->forUpdate());

            if (count($this->findForJournal($baseKey, $rvid)) >= self::MAX_VARIANTS) {
                throw new OverflowException('The journal already has the maximum number of variants');
            }

            $id = $this->insert($variant, $baseKey);
            $key = self::variantKey($baseKey, $id);
            $this->db->update(T_MAIL_TEMPLATES, ['KEY' => $key], ['ID = ?' => $id]);
            $variant->setId($id)->setKey($key);

            if (!$variant->writeTranslationFiles($key)) {
                throw new RuntimeException('The texts of the variant could not be written');
            }

            $this->db->commit();
        } catch (OverflowException $e) {
            $this->db->rollBack();
            throw $e;
        } catch (Throwable $e) {
            $this->db->rollBack();
            if ($key !== null) {
                self::discardFiles($variant, $key);
            }
            throw new RuntimeException('The variant could not be created: ' . $e->getMessage(), 0, $e);
        }

        return $variant;
    }

    private function variantsQuery(string $baseKey, int $rvid): Zend_Db_Select
    {
        return $this->db->select()
            ->from(['variant' => T_MAIL_TEMPLATES])
            ->join(['parent' => T_MAIL_TEMPLATES], 'parent.ID = variant.PARENTID', [])
            ->where('variant.IS_VARIANT = 1')
            ->where('variant.RVID = ?', $rvid)
            ->where('parent.RVID IS NULL')
            ->where('parent.`KEY` = ?', $baseKey)
            ->order('variant.ID ASC');
    }

    /**
     * @return int id of the variant, which its final key is made of
     */
    private function insert(Episciences_Mail_Template $variant, string $baseKey): int
    {
        $this->db->insert(T_MAIL_TEMPLATES, [
            'PARENTID' => $variant->getParentid(),
            'IS_VARIANT' => 1,
            'RVID' => $variant->getRvid(),
            'RVCODE' => $variant->getRvcode(),
            'KEY' => self::variantKey($baseKey, 0),
            'TYPE' => $variant->getType(),
            'REFUSAL_TYPE' => $variant->getRefusalType()?->value,
        ]);

        return (int)$this->db->lastInsertId(T_MAIL_TEMPLATES);
    }

    private static function variantKey(string $baseKey, int $id): string
    {
        return Episciences_Mail_TemplatesManager::CUSTOM_KEY_PREFIX . $baseKey . '_v' . $id;
    }

    private static function discardFiles(Episciences_Mail_Template $variant, string $key): void
    {
        try {
            $variant->removeTranslationFiles($key);
        } catch (Throwable $e) {
            // The first failure is the one to report
            AppRegistry::getMonoLogger()?->warning('Files of a mail template variant could not be removed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }
}
