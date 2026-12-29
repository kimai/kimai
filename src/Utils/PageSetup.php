<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Utils;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

/**
 * @template T
 */
final class PageSetup
{
    private ?string $help = null;
    private ?string $actionName = null;
    private string $actionView = 'index';
    private string $translationDomain = 'messages';
    private array $actionPayload = [];
    /** @var DataTable<T>|null */
    private ?DataTable $dataTable = null;
    private ?FormInterface $paginationForm = null;

    public function __construct(private readonly string $title)
    {
    }

    public function setPaginationForm(FormInterface $paginationForm): void
    {
        $this->paginationForm = $paginationForm;
    }

    public function hasPaginationForm(): bool
    {
        return $this->paginationForm !== null;
    }

    public function getPaginationForm(): ?FormView
    {
        return $this->paginationForm?->createView();
    }

    public function hasDataTable(): bool
    {
        return $this->dataTable !== null;
    }

    public function hasSearchForm(): bool
    {
        return $this->dataTable !== null && $this->dataTable->getSearchForm() !== null;
    }

    /**
     * @return DataTable<T>|null
     */
    public function getDataTable(): ?DataTable
    {
        return $this->dataTable;
    }

    /**
     * @param DataTable<T>|null $dataTable
     */
    public function setDataTable(?DataTable $dataTable): void
    {
        $this->dataTable = $dataTable;
    }

    public function getHelp(): ?string
    {
        return $this->help;
    }

    /**
     * Setting a relative URL will prepend:
     * https://www.kimai.org/documentation/
     *
     * If you host your documentation on an external page,
     * you can also set an absolute URL.
     */
    public function setHelp(?string $help): void
    {
        $this->help = $help;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getActionName(): ?string
    {
        return $this->actionName;
    }

    public function setActionName(?string $actionName): void
    {
        $this->actionName = $actionName;
    }

    public function getActionView(): string
    {
        return $this->actionView;
    }

    public function setActionView(string $actionView): void
    {
        $this->actionView = $actionView;
    }

    public function getActionPayload(): array
    {
        return $this->actionPayload;
    }

    public function setActionPayload(array $actionPayload): void
    {
        $this->actionPayload = $actionPayload;
    }

    public function isTableAction(): bool
    {
        return \in_array($this->actionView, ['detail', 'custom', 'table']);
    }

    public function getTranslationDomain(): string
    {
        return $this->translationDomain;
    }

    public function setTranslationDomain(string $translationDomain): void
    {
        $this->translationDomain = $translationDomain;
    }
}
