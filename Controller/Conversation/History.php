<?php

declare(strict_types=1);

namespace Haerriz\AgenticCommerce\Controller\Conversation;

use Haerriz\AgenticCommerce\Model\Conversation\ConversationService;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Exception\LocalizedException;

class History extends Action implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private JsonFactory $jsonFactory,
        private ConversationService $service,
        private FormKeyValidator $formKeyValidator
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        if (!$this->formKeyValidator->validate($this->getRequest())) {
            return $result->setHttpResponseCode(403)->setData([
                'success' => false,
                'message' => (string)__('Your session has expired. Refresh the page and try again.')
            ]);
        }
        try {
            $clientId = $this->getRequest()->getPostValue('client_id');
            $clientId = is_string($clientId) ? $clientId : null;
            $conversationId = $this->getRequest()->getPostValue('conversation_id');
            $conversationId = is_string($conversationId) ? trim($conversationId) : '';
            $data = $conversationId !== ''
                ? $this->service->get($conversationId, $clientId, null, 'storefront')
                : $this->service->list($clientId, null, (int)$this->getRequest()->getPostValue('limit', 30), 1, 'storefront');
            return $result->setData(['success' => true, 'data' => $data]);
        } catch (LocalizedException $e) {
            $result->setHttpResponseCode(400);
            return $result->setData(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable) {
            $result->setHttpResponseCode(500);
            return $result->setData(['success' => false, 'message' => (string)__('Unable to load conversation history.')]);
        }
    }
}
