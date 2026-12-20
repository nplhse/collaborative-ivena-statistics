<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Query;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Resolves arguments marked with #[MapFilterQuery].
 *
 * The query is denormalized with the same context as #[MapQueryString]. Each top-level key with a type error or a
 * constraint violation is removed, and the rest is denormalized again. The response tells nobody which values were
 * dropped or which values exist.
 */
#[AsTargetedValueResolver]
final readonly class FilterQueryValueResolver implements ValueResolverInterface
{
    private const array CONTEXT = [
        DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
        'filter_bool' => true,
    ];

    public function __construct(
        private DenormalizerInterface $denormalizer,
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * @return iterable<int, object>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $type = $argument->getType();
        if (null === $type || !class_exists($type)) {
            return [];
        }

        $data = $request->query->all();

        try {
            $dto = $this->denormalizer->denormalize($data, $type, 'csv', self::CONTEXT);
        } catch (PartialDenormalizationException $exception) {
            foreach ($exception->getNotNormalizableValueErrors() as $error) {
                unset($data[$this->topLevelKey((string) $error->getPath())]);
            }
            $dto = $this->denormalizer->denormalize($data, $type, 'csv', self::CONTEXT);
        }

        $violations = $this->validator->validate($dto);
        if (0 === \count($violations)) {
            return [$dto];
        }

        foreach ($violations as $violation) {
            $key = $this->topLevelKey($violation->getPropertyPath());
            if ('' === $key) {
                // A violation of the whole object cannot be traced to one value: fall back to all defaults.
                $data = [];

                break;
            }
            unset($data[$key]);
        }

        return [$this->denormalizer->denormalize($data, $type, 'csv', self::CONTEXT)];
    }

    private function topLevelKey(string $path): string
    {
        return preg_split('/[.\[]/', $path, 2)[0] ?? '';
    }
}
